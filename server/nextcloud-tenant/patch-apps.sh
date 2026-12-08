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
#   - Headline prompt. Stock sends "Give me the headline of the following text ..." and the text as
#     one user message. mistral-small-2603 then returns the headline the text "already has": the
#     greeting ("Beste mevrouw De Smet,"), the first sentence, or the whole text when it is short
#     (1 usable headline in 10 texts, 8 December 2026). The wording below, as a system prompt, gave
#     30/30 headlines about the content, in the language of the text (Dutch, French, English).
#   - Topics, second round (8 December 2026): the wording above listed 17 keywords for a short set
#     of notes, deadlines included. It now asks for the main topics, at most seven, without dates,
#     amounts or names: 12/12 lists of 4 to 7 topics in the language of the text.
#   - Proofread prompt. Stock explains every correction in English whatever the language of the
#     text, lists "mistakes" in a correct text (9/9 runs on correct Dutch, French and English) and
#     suggests notations ("euros" -> "€"). Asking for reasons in the language of the text did not
#     hold on mistral-small-2603: four wordings gave English or Dutch reasons for French and German
#     text in about 4 runs out of 10. So the list has no reasons now: one "wrong → correct" line per
#     mistake, "OK" when there are none. 21/21 runs in that form (Dutch, French, English, German);
#     correct Dutch and French text gave "OK" 6/6. Known leftover: British "works" is still
#     "corrected" to "work".
#   - Free prompt (core:text2text) system prompt. Stock sends none. Asked for something it cannot
#     know ("what was our association's turnover last year?"), the model wrote a page about French
#     tax forms. With the prompt it says in one or two sentences that it cannot see the user's data
#     and asks to paste it (4/4); writing, summarising and translation prompts were unaffected
#     (5/5). The Assistant chat gets the same sentences through its common_user_instructions
#     setting (ApplicationSet), since its instructions are configuration.
#   - Updating a quota rule that does not exist fails. Stock updateRule runs an UPDATE that matches
#     nothing and still answers 200 (and inserts entity rows for the missing rule). The portal
#     re-saves its rules and recreates one only on this error, so a rule deleted in Nextcloud (by
#     hand, or by a database restore) would otherwise stay missing for good while the portal
#     believes it is there: the plan pays and, with the gate above, cannot use AI.
#   - A task without a user is refused (ai-addon.md 16.3). Stock isQuotaExceeded logs "Cannot check
#     quota for anonymous user" and allows the call, so any code that schedules a task without a
#     user would get unlimited use past the gate above.
#
# assistant (pinned 4.2.0; ai-addon.md 16.3): no AI entry points for a user the app is not enabled
# for. Its listeners and capability run for every user whatever the group list (measured on 35.0.2
# with a user outside it): the capability listed "Summarize using AI" for the desktop and mobile
# clients, the Files page loaded the file actions, and every page loaded the Assistant script with
# "enabled". Each now checks the app's group list first.
#
# mail (ai-addon.md 16.6): Mail's AI is one instance-wide switch (llm_processing).
#   - Per-user check: llm_processing on, the assistant app enabled for the user (the portal's plan
#     groups) and the user's own Assistant switch (Personal settings -> Assistant) not off. The Mail
#     page's AI flags and every AI call (thread summary, suggested replies, event data, follow-up,
#     message summaries) use it. The migrate Job sets llm_processing only when it finds this patch.
#   - No AI on mail nobody opened: the listeners that summarise new mail and queue follow-up checks
#     on sent mail return at once, and the follow-up flag is off.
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
    "\$topicsSystemPrompt = 'Extract the main topics of the user\\'s text: at most seven, each one to three words. Leave out dates, amounts, deadlines and names of people. Reply in the same language as the user\\'s text. Output only the topics, comma separated.';"

  # 3b. Headline: the instruction becomes a system prompt with a wording Mistral follows. The plain
  #     completion path (not used with Mistral) keeps the instruction in front of the text.
  H="${O}/lib/TaskProcessing/HeadlineProvider.php"
  replace_once "${H}" \
    "\$prompt = 'Give me the headline of the following text in its original language. Do not output the language. Output only the headline without any quotes or additional punctuation.' . \"\\n\\n\" . \$prompt;" \
    "\$headlineSystemPrompt = 'Write a headline for the user\\'s text: one short line of at most ten words that says what the text is about. Write it in the language of the text: English text gets an English headline, Dutch text a Dutch headline, and so on. Never translate. Do not use the greeting or the first line of the text as the headline. Only return the headline, without quotes and without a full stop at the end.';"
  replace_once "${H}" \
    "createChatCompletion(\$userId, \$model, \$prompt, null, null, 1, \$maxTokens);" \
    "createChatCompletion(\$userId, \$model, \$prompt, \$headlineSystemPrompt, null, 1, \$maxTokens);"
  replace_once "${H}" \
    "createCompletion(\$userId, \$prompt, 1, \$model, \$maxTokens);" \
    "createCompletion(\$userId, \$headlineSystemPrompt . \"\\n\\n\" . \$prompt, 1, \$model, \$maxTokens);"

  # 3c. Proofread: one "wrong → correct" line per mistake, no explanations, "OK" when there are none.
  P="${O}/lib/TaskProcessing/ProofreadProvider.php"
  KEEP=" Only list real mistakes: do not list words, numbers or notations that are already correct, do not change formal or informal address (je, u, tu, vous), and do not suggest style or formatting preferences."
  replace_once "${P}" \
    "'minimal' => 'List only grammatical and spelling errors that clearly affect meaning or readability, and list how to correct them.'," \
    "'minimal' => 'List only the spelling and grammar mistakes that clearly affect meaning or readability, and how to correct them.${KEEP}',"
  replace_once "${P}" \
    "'strict' => 'List every conceivable issue, including minor grammar rules, and list how to correct them. Also flag redundancy, and phrasing that could be clearer.'," \
    "'strict' => 'List every issue, including minor grammar rules, and how to correct it. Also flag redundancy and phrasing that could be clearer.',"
  replace_once "${P}" \
    "default => 'List all spelling and grammar mistakes and list how to correct them.'," \
    "default => 'List all spelling and grammar mistakes and how to correct them.${KEEP}',"
  replace_once "${P}" \
    "return 'Proofread the following text. ' . \$instruction . ' Output only the list.';" \
    "return 'Proofread the user\\'s text. ' . \$instruction . ' Output one line per mistake and nothing else, in this form: wrong → correct. On the left put only the wrong word, or the few words needed to show the mistake (never a whole sentence), exactly as written. On the right put the correction of those words. Do not add explanations, comments or the corrected text. If there are no mistakes, output only: OK';"

  # 3d. Free prompt: a system prompt that says what the model cannot see (both chat paths, streamed
  #     and not). The plain completion path (not used with Mistral) is left as it is.
  T2T="${O}/lib/TaskProcessing/TextToTextProvider.php"
  replace_once "${T2T}" \
    "${TAB}${TAB}\$prompt = \$input['input'];${NL}" \
    "${TAB}${TAB}\$prompt = \$input['input'];${NL}${TAB}${TAB}// gantara: the model sees only the message (gantara-portal docs/ai-addon.md 7.5)${NL}${TAB}${TAB}\$gantaraSystemPrompt = 'You cannot see the user\\'s files, mail, calendar, contacts or any other data in this workspace, and you cannot look things up online. You only know what the user writes or pastes into the message. If a request needs information you do not have, say so in one or two sentences and ask the user to paste it. Do not guess, and do not make up figures, names or dates.';${NL}"
  replace_once "${T2T}" \
    "createStreamedChatCompletion(\$userId, \$model, \$prompt, null, null, 1, \$maxTokens);" \
    "createStreamedChatCompletion(\$userId, \$model, \$prompt, \$gantaraSystemPrompt, null, 1, \$maxTokens);"
  replace_once "${T2T}" \
    "createChatCompletion(\$userId, \$model, \$prompt, null, null, 1, \$maxTokens);" \
    "createChatCompletion(\$userId, \$model, \$prompt, \$gantaraSystemPrompt, null, 1, \$maxTokens);"

  # 4. Updating a rule that does not exist is an error (HTTP 400 "Rule not found"), not a silent no-op.
  UPD="${TAB}${TAB}\$this->validateEntities(\$rule['entities']);${NL}${TAB}${TAB}\$this->quotaRuleMapper->updateRule(\$id, "
  CHK="${TAB}${TAB}\$this->validateEntities(\$rule['entities']);${NL}"
  CHK="${CHK}${TAB}${TAB}// gantara: a rule that does not exist cannot be updated (gantara-portal docs/ai-addon.md 6.2)${NL}"
  CHK="${CHK}${TAB}${TAB}if (!in_array(\$id, array_map(static fn (\$r) => \$r->getId(), \$this->quotaRuleMapper->getRules()), true)) {${NL}"
  CHK="${CHK}${TAB}${TAB}${TAB}throw new Exception('Rule not found');${NL}${TAB}${TAB}}${NL}"
  CHK="${CHK}${TAB}${TAB}\$this->quotaRuleMapper->updateRule(\$id, "
  replace_once "${O}/lib/Service/QuotaRuleService.php" "${UPD}" "${CHK}"

  # 5. A task without a user is refused instead of unlimited.
  ANON="${TAB}${TAB}if (\$userId === null) {${NL}${TAB}${TAB}${TAB}\$this->logger->warning('Cannot check quota for anonymous user', ['app' => Application::APP_ID]);${NL}${TAB}${TAB}${TAB}return false;${NL}"
  NOANON="${TAB}${TAB}if (\$userId === null) {${NL}${TAB}${TAB}${TAB}// gantara: a task without a user gets no AI (gantara-portal docs/ai-addon.md 16.3)${NL}"
  NOANON="${NOANON}${TAB}${TAB}${TAB}\$this->logger->warning('Refused AI for a task without a user', ['app' => Application::APP_ID]);${NL}${TAB}${TAB}${TAB}return true;${NL}"
  replace_once "${O}/lib/Service/OpenAiAPIService.php" "${ANON}" "${NOANON}"

  rm -f "${O}/appinfo/signature.json"
  for f in Service/OpenAiAPIService.php Service/QuotaRuleService.php TaskProcessing/SummaryProvider.php TaskProcessing/TopicsProvider.php TaskProcessing/HeadlineProvider.php TaskProcessing/ProofreadProvider.php TaskProcessing/TextToTextProvider.php; do
    php -l "${O}/lib/${f}" >/dev/null || { echo "patch-apps: ERROR ${f} does not parse after patching"; exit 1; }
  done
  echo "patch-apps: integration_openai patched (quota gate, summary + topics + headline + proofread + free prompts, rule update check, no-user tasks)"
else
  echo "patch-apps: integration_openai not baked, skipped"
fi

# --- assistant --------------------------------------------------------------------------------
A="${CUSTOM_APPS}/assistant"
if [ -d "${A}" ]; then
  TAB="$(printf '\t')"
  NL='
'
  ENABLED="\\OCP\\Server::get(\\OCP\\App\\IAppManager::class)->isEnabledForUser(Application::APP_ID)"
  NOTE="// gantara: no AI entry points for a user the app is not enabled for (gantara-portal docs/ai-addon.md 16.3)"

  # 1. Capabilities: `enabled: false` and no client_integration (the Files menu entries).
  ANONCAP="${TAB}${TAB}if (\$this->userId === null) {${NL}${TAB}${TAB}${TAB}return \$capabilities;${NL}${TAB}${TAB}}${NL}"
  USERCAP="${ANONCAP}${TAB}${TAB}${NOTE}${NL}${TAB}${TAB}if (!${ENABLED}) {${NL}"
  USERCAP="${USERCAP}${TAB}${TAB}${TAB}\$capabilities[Application::APP_ID]['enabled'] = false;${NL}${TAB}${TAB}${TAB}return \$capabilities;${NL}${TAB}${TAB}}${NL}"
  replace_once "${A}/lib/Capabilities.php" "${ANONCAP}" "${USERCAP}"

  # 2. Files page: no file actions or new-file entries.
  EVT="${TAB}${TAB}if (!\$event instanceof LoadAdditionalScriptsEvent) {${NL}${TAB}${TAB}${TAB}return;${NL}${TAB}${TAB}}${NL}"
  replace_once "${A}/lib/Listener/LoadAdditionalScriptsListener.php" "${EVT}" \
    "${EVT}${TAB}${TAB}${NOTE}${NL}${TAB}${TAB}if (!${ENABLED}) {${NL}${TAB}${TAB}${TAB}return;${NL}${TAB}${TAB}}${NL}"

  # 3. Every page: no Assistant script (the header button and its forms).
  REF="${TAB}${TAB}\$this->eventDispatcher->dispatchTyped(new RenderReferenceEvent());${NL}"
  replace_once "${A}/lib/Listener/BeforeTemplateRenderedListener.php" "${REF}" \
    "${REF}${NL}${TAB}${TAB}${NOTE}${NL}${TAB}${TAB}if (!${ENABLED}) {${NL}${TAB}${TAB}${TAB}return;${NL}${TAB}${TAB}}${NL}"

  rm -f "${A}/appinfo/signature.json"
  for f in Capabilities.php Listener/LoadAdditionalScriptsListener.php Listener/BeforeTemplateRenderedListener.php; do
    php -l "${A}/lib/${f}" >/dev/null || { echo "patch-apps: ERROR assistant ${f} does not parse after patching"; exit 1; }
  done
  echo "patch-apps: assistant patched (capability, Files entries and page script per user)"
else
  echo "patch-apps: assistant not baked, skipped"
fi

# --- mail -------------------------------------------------------------------------------------
M="${CUSTOM_APPS}/mail"
if [ -d "${M}" ]; then
  TAB="$(printf '\t')"
  NL='
'
  AI="${M}/lib/Service/AiIntegrations/AiIntegrationsService.php"
  # 1. The per-user check. Its marker comment is what the migrate Job looks for before it sets
  #    llm_processing, so an image without this patch keeps Mail's AI off.
  GLOBAL="${TAB}public function isLlmProcessingEnabled(): bool {${NL}${TAB}${TAB}return \$this->appConfig->getValueBool(Application::APP_ID, ConfigLexicon::LLM_PROCESSING, false);${NL}${TAB}}${NL}"
  PERUSER="${GLOBAL}${NL}${TAB}/**${NL}"
  PERUSER="${PERUSER}${TAB} * gantara: per-user AI (gantara-portal docs/ai-addon.md 16.6). llm_processing on, the assistant app${NL}"
  PERUSER="${PERUSER}${TAB} * enabled for the user (the portal's plan groups), and the user's own Assistant switch not off.${NL}${TAB} */${NL}"
  PERUSER="${PERUSER}${TAB}public function isLlmProcessingEnabledForUser(?string \$userId): bool {${NL}"
  PERUSER="${PERUSER}${TAB}${TAB}if (\$userId === null || !\$this->isLlmProcessingEnabled()) {${NL}${TAB}${TAB}${TAB}return false;${NL}${TAB}${TAB}}${NL}"
  PERUSER="${PERUSER}${TAB}${TAB}\$user = \$this->userManager->get(\$userId);${NL}"
  PERUSER="${PERUSER}${TAB}${TAB}if (\$user === null || !\\OCP\\Server::get(\\OCP\\App\\IAppManager::class)->isEnabledForUser('assistant', \$user)) {${NL}${TAB}${TAB}${TAB}return false;${NL}${TAB}${TAB}}${NL}"
  PERUSER="${PERUSER}${TAB}${TAB}return \\OCP\\Server::get(\\OCP\\IConfig::class)->getUserValue(\$userId, 'assistant', 'assistant_enabled', '1') === '1';${NL}${TAB}}${NL}"
  replace_once "${AI}" "${GLOBAL}" "${PERUSER}"

  # Every AI call checks it first. requiresFollowUp has a multi-line signature.
  guard() { # <signature line(s)> <user expression> <return value>
    replace_once "${AI}" "$1" "$1${TAB}${TAB}if (!\$this->isLlmProcessingEnabledForUser($2)) {${NL}${TAB}${TAB}${TAB}return$3;${NL}${TAB}${TAB}}${NL}"
  }
  guard "${TAB}public function summarizeMessages(Account \$account, array \$messages): void {${NL}" "\$account->getUserId()" ""
  guard "${TAB}public function summarizeThread(Account \$account, string \$threadId, array \$messages, string \$currentUserId): ?string {${NL}" "\$currentUserId" " null"
  guard "${TAB}public function generateEventData(Account \$account, string \$threadId, array \$messages, string \$currentUserId): ?EventData {${NL}" "\$currentUserId" " null"
  guard "${TAB}public function getSmartReply(Account \$account, Mailbox \$mailbox, Message \$message, string \$currentUserId): ?array {${NL}" "\$currentUserId" " []"
  guard "${TAB}${TAB}string \$currentUserId,${NL}${TAB}): bool {${NL}" "\$currentUserId" " false"

  # 2. The Mail page's AI flags, for the user viewing it. Follow-up stays off: it is background AI.
  PC="${M}/lib/Controller/PageController.php"
  for state in llm_summaries_available llm_translation_enabled llm_freeprompt_available; do
    replace_once "${PC}" "${TAB}${TAB}${TAB}'${state}',${NL}${TAB}${TAB}${TAB}\$this->aiIntegrationsService->isLlmProcessingEnabled() &&" \
      "${TAB}${TAB}${TAB}'${state}',${NL}${TAB}${TAB}${TAB}\$this->aiIntegrationsService->isLlmProcessingEnabledForUser(\$this->userId) &&"
  done
  replace_once "${PC}" "${TAB}${TAB}${TAB}'llm_followup_available',${NL}${TAB}${TAB}${TAB}\$this->aiIntegrationsService->isLlmProcessingEnabled()${NL}" \
    "${TAB}${TAB}${TAB}'llm_followup_available',${NL}${TAB}${TAB}${TAB}// gantara: no follow-up checks, they are background AI (gantara-portal docs/ai-addon.md 16.6)${NL}${TAB}${TAB}${TAB}false && \$this->aiIntegrationsService->isLlmProcessingEnabled()${NL}"

  # 3. No AI on mail nobody opened: the two background listeners return at once.
  BG="${TAB}${TAB}// gantara: no AI on mail nobody opened (gantara-portal docs/ai-addon.md 16.6)${NL}${TAB}${TAB}return;${NL}"
  SUMH="${TAB}public function handle(Event \$event): void {${NL}${TAB}${TAB}if (\$this->appConfig->getAppValueBool(ConfigLexicon::LLM_PROCESSING, false) === false) {${NL}"
  replace_once "${M}/lib/Listener/NewMessagesSummarizeListener.php" "${SUMH}" \
    "${TAB}public function handle(Event \$event): void {${NL}${BG}${TAB}${TAB}if (\$this->appConfig->getAppValueBool(ConfigLexicon::LLM_PROCESSING, false) === false) {${NL}"
  FUPH="${TAB}public function handle(Event \$event): void {${NL}${TAB}${TAB}if (!(\$event instanceof NewMessagesSynchronized)) {${NL}"
  replace_once "${M}/lib/Listener/FollowUpClassifierListener.php" "${FUPH}" \
    "${TAB}public function handle(Event \$event): void {${NL}${BG}${TAB}${TAB}if (!(\$event instanceof NewMessagesSynchronized)) {${NL}"

  rm -f "${M}/appinfo/signature.json"
  for f in Service/AiIntegrations/AiIntegrationsService.php Controller/PageController.php \
           Listener/NewMessagesSummarizeListener.php Listener/FollowUpClassifierListener.php; do
    php -l "${M}/lib/${f}" >/dev/null || { echo "patch-apps: ERROR mail ${f} does not parse after patching"; exit 1; }
  done
  echo "patch-apps: mail patched (per-user AI, no background AI)"
else
  echo "patch-apps: mail not baked, skipped"
fi

echo "patch-apps: done"
