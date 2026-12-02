#!/bin/sh
# Build-time patches to baked appstore apps (runs after install-apps.sh). Core and shipped apps
# are not patched: their integrity check would flag the files on every tenant. The DAV and Deck
# isolation that patch-isolation.php used to patch in is the gantara_isolation app now.
#
# Patched files no longer match the app's signature, so each patched app's appinfo/signature.json is
# removed; for non-shipped apps Nextcloud only runs the integrity check when that file exists.
# Each patch must apply exactly once, so an upstream change fails the build instead of silently
# shipping unpatched code. Re-check the patterns whenever a patched app is bumped.
#
# integration_google: request the narrowest Google OAuth scopes, as required by Google's OAuth
# verification (least privilege; the consent screen must show exactly the scopes declared in the
# Cloud Console Data Access page):
#   - calendar.readonly -> calendar.calendarlist.readonly. The import only calls calendarList.list,
#     colors.get and events.list; per the Calendar API discovery document the first two accept
#     calendar.calendarlist.readonly and events.list accepts calendar.events.readonly (already
#     requested). calendar.readonly also subsumed calendar.events.readonly on the consent screen.
#   - contacts.other.readonly dropped: the optional "Include other contacts" toggle is hidden when
#     the scope is not granted, and the otherContacts calls only run behind that toggle.
#
# integration_openai (pinned 5.0.0 in the build's app list; gantara-portal docs/ai-addon.md):
#   - "No quota rule, no AI" (ai-addon.md 5.3). Enabling the app for some groups only hides the UI:
#     its TaskProcessing providers are registered for every user, so anyone could queue AI tasks
#     through the OCS API (measured in Phase 0). isQuotaExceeded runs in the worker before every
#     model call; it now refuses a user to whom no quota rule applies. Plans with AI get a rule
#     from the portal; staff get one for `admin`.
#   - Summary and topics system prompts (ai-addon.md 7.5). With Mistral, the stock wording made the
#     model answer English text in Spanish/Portuguese (German on Large). Measured on
#     mistral-small-2603: the summary wording below was right 45/45 (English, with and without the
#     bullet/sentence format suffixes, Dutch, French); a softer "reply in the same language" wording
#     still drifted ~1 in 10 on English. The topics wording was right 37/37.
#   - Updating a quota rule that does not exist fails. Stock updateRule runs an UPDATE that matches
#     nothing and still answers 200 (and inserts entity rows for the missing rule). The portal
#     re-saves its rules and recreates one only on this error, so a rule deleted in Nextcloud (by
#     hand, or by a database restore) would otherwise stay missing for good while the portal
#     believes it is there: the plan pays and, with the gate above, cannot use AI.
set -eu

CUSTOM_APPS=/usr/src/nextcloud/custom_apps

replace_once() {
  file="$1"; from="$2"; to="$3"
  # Counted with perl, not grep: grep -F splits a multi-line pattern into one pattern per line.
  n="$(FROM="${from}" perl -0ne '$c = () = /\Q$ENV{FROM}\E/g; print $c' "${file}")"
  [ "${n}" -eq 1 ] || { echo "patch-apps: ERROR expected 1 match of '${from}' in ${file}, found ${n}"; exit 1; }
  FROM="${from}" TO="${to}" perl -0pi -e 's/\Q$ENV{FROM}\E/$ENV{TO}/' "${file}"
}

# --- integration_google -----------------------------------------------------------------------
G="${CUSTOM_APPS}/integration_google"
if [ -d "${G}" ]; then
  JS="${G}/js/integration_google-personalSettings.mjs"
  PHP="${G}/lib/Controller/ConfigController.php"
  AUTH="https://www.googleapis.com/auth"

  replace_once "${JS}" "\"${AUTH}/calendar.readonly\"" "\"${AUTH}/calendar.calendarlist.readonly\""
  replace_once "${JS}" ",\"${AUTH}/contacts.other.readonly\"" ""
  replace_once "${PHP}" "'${AUTH}/calendar.readonly'" "'${AUTH}/calendar.calendarlist.readonly'"
  rm -f "${G}/appinfo/signature.json"

  echo "patch-apps: integration_google scopes requested:"
  grep -oE "${AUTH}/[a-z.]+|\"openid\"|\"profile\"" "${JS}" | sort -u
else
  echo "patch-apps: integration_google not baked, skipped"
fi

# --- integration_openai -----------------------------------------------------------------------
O="${CUSTOM_APPS}/integration_openai"
if [ -d "${O}" ]; then
  TAB="$(printf '\t')"
  NL='
'
  # 1. No quota rule, no AI. The getRule line alone also occurs in createQuotaUsage; with the
  #    following $quota line it is unique to isQuotaExceeded.
  RULE="${TAB}${TAB}\$rule = \$this->quotaRuleService->getRule(\$type, \$userId);${NL}"
  QUOTA="${TAB}${TAB}\$quota = \$rule['amount'];${NL}"
  GATE="${RULE}${TAB}${TAB}// gantara: no quota rule applies -> no AI (gantara-portal docs/ai-addon.md 5.3)${NL}"
  GATE="${GATE}${TAB}${TAB}if (\$rule['id'] === null) {${NL}${TAB}${TAB}${TAB}return true;${NL}${TAB}${TAB}}${NL}${QUOTA}"
  replace_once "${O}/lib/Service/OpenAiAPIService.php" "${RULE}${QUOTA}" "${GATE}"

  # 2. Summary system prompt (the format/complexity sentences are still appended after it).
  replace_once "${O}/lib/TaskProcessing/SummaryProvider.php" \
    "'You are a helpful assistant that summarizes text in the same language as the text. '${NL}${TAB}${TAB}${TAB}${TAB}${TAB}. 'You should only return the summary without any additional information. ';" \
    "'Summarize the user\\'s text in the language it is written in: English text gets an English summary, Dutch text a Dutch summary, and so on. Never translate. Only return the summary. ';"

  # 3. Topics system prompt (chat endpoint path, the one used with Mistral).
  replace_once "${O}/lib/TaskProcessing/TopicsProvider.php" \
    "\$topicsSystemPrompt = 'Extract topics from the following text. Detect the language of the text. Use the same language as the text. Output only the topics, comma separated.';" \
    "\$topicsSystemPrompt = 'Extract the topics of the user\\'s text. Reply in the same language as the user\\'s text. Output only the topics, comma separated.';"

  # 4. Updating a rule that does not exist is an error (HTTP 400 "Rule not found"), not a silent no-op.
  UPD="${TAB}${TAB}\$this->validateEntities(\$rule['entities']);${NL}${TAB}${TAB}\$this->quotaRuleMapper->updateRule(\$id, "
  CHK="${TAB}${TAB}\$this->validateEntities(\$rule['entities']);${NL}"
  CHK="${CHK}${TAB}${TAB}// gantara: a rule that does not exist cannot be updated (gantara-portal docs/ai-addon.md 6.2)${NL}"
  CHK="${CHK}${TAB}${TAB}if (!in_array(\$id, array_map(static fn (\$r) => \$r->getId(), \$this->quotaRuleMapper->getRules()), true)) {${NL}"
  CHK="${CHK}${TAB}${TAB}${TAB}throw new Exception('Rule not found');${NL}${TAB}${TAB}}${NL}"
  CHK="${CHK}${TAB}${TAB}\$this->quotaRuleMapper->updateRule(\$id, "
  replace_once "${O}/lib/Service/QuotaRuleService.php" "${UPD}" "${CHK}"

  rm -f "${O}/appinfo/signature.json"
  for f in Service/OpenAiAPIService.php Service/QuotaRuleService.php TaskProcessing/SummaryProvider.php TaskProcessing/TopicsProvider.php; do
    php -l "${O}/lib/${f}" >/dev/null || { echo "patch-apps: ERROR ${f} does not parse after patching"; exit 1; }
  done
  echo "patch-apps: integration_openai patched (quota gate, summary + topics prompts, rule update check)"
else
  echo "patch-apps: integration_openai not baked, skipped"
fi

echo "patch-apps: done"
