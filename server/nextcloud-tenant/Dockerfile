# Stateless multi-replica Nextcloud image (Phase 2 — see docs/ha-nextcloud-stateless.md).
#
# WHY: in stateless mode every pod gets an EPHEMERAL /var/www/html (emptyDir), so apps can
# no longer be installed at runtime by the before-starting hook onto a shared PVC. Instead the
# plan's apps are BAKED into the image here (into /usr/src/nextcloud/custom_apps, which the
# official entrypoint copies into each pod's webroot on start). Enabling/config of those apps
# still happens once per deploy in the PreSync migration Job (templates/migrate-job.yaml).
#
# This image is OPT-IN: nothing uses it unless a tenant sets stateless.enabled=true and points
# stateless.image at the built tag. The default (RWO PVC, single replica) image stays the stock
# nextcloud:<tag> referenced in charts/nextcloud-tenant/values.yaml.
#
# Built + pushed by .github/workflows/build-nextcloud-tenant.yml to
# ghcr.io/dunetrails/nextcloud-tenant. To build locally instead:
#   docker build -t ghcr.io/dunetrails/nextcloud-tenant:35.0.4-all-fpm-9 \
#     --build-arg APPS="$(sed -e 's/#.*//' images/nextcloud-tenant/apps.txt | xargs)" \
#     images/nextcloud-tenant
#
# APPS lists only NON-shipped apps that the plans use (docs/plans.md). Rules:
#   - Do NOT add SHIPPED apps. Nextcloud Server bundles them into the base image, so baking would
#     duplicate the copy. Shipped on NC35 includes e.g. twofactor_totp (since NC25) and circles
#     (Teams) — circles is enabled by tenants but must NOT be listed here.
#   - An app with no appstore release for the target major can still be baked from a built tarball
#     with the pinned-url form "id@<url>" (see install-apps.sh). As of NC35 nothing needs this.
#   - tasks is not baked, by choice rather than necessity: 0.18.1 does support NC35 (it capped at
#     33 for the whole NC34 cycle, which is why it was dropped). Add "tasks" here and to the plan
#     app lists in the ApplicationSet if a plan wants it.
#
# FLAVOR (apache vs fpm): the base in the FROM line decides the web-tier flavor. The app baking
# and PHP ini baking below are flavor-agnostic.
#   - fpm    : FROM nextcloud:<version>-fpm@sha256:...     -> publish e.g. :35.0.4-all-fpm-1
#   - apache : FROM nextcloud:<version>-apache@sha256:...  -> publish e.g. :35.0.4-all-1   (mod_php)
# All three tenants run the fpm flavor (docs/ha-nextcloud-fpm.md), so the FROM line is the fpm base.
# The chart selects the flavor per tenant via stateless.webServer (apache|fpm); the fpm flavor
# adds an nginx sidecar in front of php-fpm (docs/ha-nextcloud-fpm.md). Point stateless.image at
# the tag whose flavor matches stateless.webServer.

# PHP2Shell (CVE-2026-109618/CVE-2026-109619): 35.0.1 and older bases ship PHP 8.5.11, which is
# vulnerable. Build from 35.0.2-fpm (PHP 8.5.12) or newer.
#
# THE BASE IS FIXED BY ITS DIGEST. Docker Hub republishes a tag such as 35.0.4-fpm in place (a new
# PHP patch, OS packages), so the tag alone is not one image: 35.0.4-fpm was PHP 8.5.13 on
# 2026-12-10 and PHP 8.5.14 on 2026-12-17. With the digest, a rebuild for a change of our own
# keeps the base the tenants already run, and a newer base is a line changed in a PR.
#   - A republished base (same tag, new digest) or a new Nextcloud patch: Renovate opens a PR
#     "Nextcloud tenant base image" that changes this line. Merging it changes no tenant; the next
#     image built from main has the new base. Treat that image as an update
#     (docs/nextcloud-upgrade.md).
#   - By hand: `docker buildx imagetools inspect nextcloud:<tag>` prints the digest.
#   - Tag and digest must agree: the build workflow compares the digest's Nextcloud version with
#     the tag and with image_tag.
# Keep the Nextcloud version the SAME as the version you are upgrading to (the migrate Job takes
# it from the image).
FROM nextcloud:35.0.4-fpm@sha256:418a857f2bc7e89fc74043f34f270d4a29b3ddeed5d3e746c60843efa0a53c6c

# Space-separated app ids to bake in. Keep this aligned with the tenant's plan app set
# (docs/plans.md). ExApps (app_api) are intentionally NOT included.
ARG APPS=""

COPY install-apps.sh /usr/local/bin/install-apps.sh
# Build-time source patches to baked apps (see the script header for what and why).
COPY patch-apps.sh /usr/local/bin/
# Our own app: the Files sharing rule for DAV principals, DAV sharing, Deck and the OCS user
# lookup (see its
# appinfo/info.xml and docs/plans.md "Contacts and calendar on the shared instance"). It ships
# no signature.json, so the integrity check skips it; the migrate Job enables it on
# userIsolation tenants only. Its tests/ stay out of the image (.dockerignore).
COPY gantara_isolation/ /usr/src/nextcloud/custom_apps/gantara_isolation/
# Our own app: the admin-only API the gantara-portal uses to add a customer's Gantara Mail mailbox
# to their Nextcloud Mail when they set its password (gantara_mail/appinfo/info.xml, docs/gantara-mail.md
# "Nextcloud Mail on the shared instance"). Like gantara_isolation: no signature.json, tests/ kept out
# of the image, enabled by the migrate Job on mailByPortal tenants only.
COPY gantara_mail/ /usr/src/nextcloud/custom_apps/gantara_mail/
# Our own app: shows the platform notice (a planned or running update, written in Git in
# clusters/prod/apps/maintenance-page/notice.yaml) as a banner to signed-in users
# (gantara_notice/appinfo/info.xml, docs/maintenance-notice.md). Like the two above: no
# signature.json, tests/ kept out of the image. The migrate Job enables it on every tenant.
COPY gantara_notice/ /usr/src/nextcloud/custom_apps/gantara_notice/
# jq/curl are only needed at build time to resolve+fetch app tarballs; purge them after so the
# runtime image stays the stock image plus the baked custom_apps (no extra runtime surface).
# apt-get upgrade: the nextcloud:<tag> base is only republished occasionally, so its Debian
# packages lag trixie-security; upgrading here is what makes a rebuild pick up OS fixes.
RUN set -eux; \
    apt-get update; \
    apt-get upgrade -y --no-install-recommends; \
    apt-get install -y --no-install-recommends jq curl ca-certificates; \
    chmod +x /usr/local/bin/install-apps.sh /usr/local/bin/patch-apps.sh; \
    /usr/local/bin/install-apps.sh ${APPS}; \
    /usr/local/bin/patch-apps.sh; \
    chown -R www-data:www-data /usr/src/nextcloud/custom_apps; \
    rm -f /usr/local/bin/install-apps.sh /usr/local/bin/patch-apps.sh; \
    apt-get purge -y --auto-remove jq curl; \
    rm -rf /var/lib/apt/lists/*

# Apps now live in /usr/src/nextcloud/custom_apps and ship with every pod's webroot copy.

# Starter files copied into a new account's Files on its first login (docs/starter-files.md).
# Outside the webroot on purpose: nginx can never serve it, and the entrypoint's webroot copy
# leaves it alone. Inert until a tenant points skeletondirectory at /opt/gantara/skeleton/{lang}
# (customer file starterFiles: true); Nextcloud resolves {lang} as nl_BE -> nl -> default.
COPY skeleton/ /opt/gantara/skeleton/

# Bake the PHP INI overrides into the image conf.d. WHY here (not only via the chart's
# nextcloud.phpConfigs): php-fpm reads php.ini directives from /usr/local/etc/php/conf.d just like
# apache/CLI, BUT the Helm chart mounts phpConfigs into /usr/local/etc/php-fpm.d when the nginx
# (fpm) sidecar is enabled — that dir is for FPM *pool* config, not php.ini, so an opcache/apcu
# .ini placed there is ignored. Baking into conf.d makes these apply under BOTH flavors. For the
# apache flavor the chart ALSO mounts the same-named files from nextcloud.phpConfigs on top (same
# content) — harmless. Keep in sync with charts/nextcloud-tenant/values.yaml nextcloud.phpConfigs.
#   - opcache: interned strings / accelerated files / memory bumped past the shipped defaults that
#     Nextcloud+apps exceed (clears the "interned strings buffer nearly full" admin warning).
#     max_accelerated_files raised to 32531 (next prime step) since the full app set (~58 enabled)
#     pushes past 20000 cached scripts.
#   - opcache.validate_timestamps=0: the webroot is a BAKED, IMMUTABLE emptyDir seeded from this image
#     and replaced wholesale on every deploy (new pod = new webroot), so PHP never needs to stat() each
#     include looking for edits. Turning revalidation off removes that per-request filesystem work (a
#     latency win) and makes revalidate_freq moot. TRADE-OFF: opcache will NOT notice on-disk code
#     changes without a PHP restart — which is exactly the deploy model here (pods are recreated on any
#     image change), so it is safe. Do NOT set this on a mutable/PVC webroot.
#   - apcu on CLI: memcache.local => APCu is a no-op under the CLI SAPI (cron sidecar, migrate Job,
#     preview:pre-generate CronJob) without this.
#   - opcache.jit=off + jit_buffer_size=0: the base's opcache-recommended.ini turns the tracing JIT ON
#     (jit=1255, 8M buffer). JIT is the likeliest cause of a corrupted opcache (HTTP 500 until a
#     php-fpm reload) and gains little for Nextcloud; the opcache itself stays enabled.
RUN set -eux; \
    mkdir -p /usr/local/etc/php/conf.d; \
    printf '%s\n' \
      'opcache.interned_strings_buffer=24' \
      'opcache.max_accelerated_files=32531' \
      'opcache.memory_consumption=256' \
      'opcache.revalidate_freq=60' \
      'opcache.validate_timestamps=0' \
      'opcache.jit=off' \
      'opcache.jit_buffer_size=0' \
      > /usr/local/etc/php/conf.d/zz-opcache-overrides.ini; \
    printf '%s\n' 'apc.enable_cli=1' > /usr/local/etc/php/conf.d/zz-apcu-cli.ini; \
    # Nextcloud never uses session upload progress (it does its own chunked uploads); disabling
    # it is a free hardening win recommended alongside the PHP2Shell advisory.
    printf '%s\n' 'session.upload_progress.enabled=0' \
      > /usr/local/etc/php/conf.d/zz-session-upload-progress.ini
