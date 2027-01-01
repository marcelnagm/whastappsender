# Integrations setup guide

Covers external services except Stripe and other billing/payment gateways (documented elsewhere) and chat channels, unless needed here.

"Not verified" means the detail was not confirmed in this repository or an official source. Vendor console menus change; follow the vendor docs if they differ.

## General

- Set `APP_URL` to the public https address; callback and webhook URLs are built from it.
- After editing `.env`, run `php artisan config:clear` (or rebuild with `config:cache`).
- Scheduled features need cron running `php artisan schedule:run` every minute; queued jobs need a queue worker.
- Checks are read-only: `php artisan integrations:check [name|group]` (groups `ai`, `channels`, `payments`, `services`). `ok` = key accepted; `reachable` = host answered, no key tested; `auth_failed`, `error`, `unreachable` make the command fail.

## AI providers

Common steps:

1. Create an account at the provider and an API key at the URL below (billing or quota rules are the provider's).
2. Either set the `.env` key (shared by users who leave their own empty), or have each user enter it in **AI agents** > agent > **API key**.
3. In the agent, choose **Provider** and **Model** (any model id can be typed).
4. Test: **Test connection** in the agent form. For `.env` keys: `php artisan integrations:check ai` (or a provider id, e.g. `groq`).

| Provider (id) | Key console | `.env` key |
|---|---|---|
| Groq (`groq`) | https://console.groq.com/keys | `GROQ_API_KEY` |
| OpenAI (`openai`) | https://platform.openai.com/api-keys | `OPENAI_API_KEY` |
| Anthropic (`anthropic`) | https://console.anthropic.com/settings/keys | `ANTHROPIC_API_KEY` |
| Google Gemini (`gemini`) | https://aistudio.google.com/apikey | `GEMINI_API_KEY` |
| DeepSeek (`deepseek`) | https://platform.deepseek.com/api_keys | `DEEPSEEK_API_KEY` |
| Mistral (`mistral`) | https://console.mistral.ai/api-keys | `MISTRAL_API_KEY` |
| OpenRouter (`openrouter`) | https://openrouter.ai/keys | `OPENROUTER_API_KEY` |

Optional: `AI_TIMEOUT`, `AI_BUSINESS_TZ`, `AI_BUSINESS_START`, `AI_BUSINESS_END`, `AI_INSIGHT_MODEL_GROQ`, `AI_INSIGHT_MODEL_OPENAI`, `AI_INSIGHT_MODEL_ANTHROPIC`.

Media models (override only if needed):

- Groq: `AI_TRANSCRIPTION_MODEL_GROQ`, `AI_VISION_MODEL_GROQ`, `AI_SPEECH_MODEL_GROQ`, `AI_SPEECH_VOICE_GROQ`.
- OpenAI: `AI_TRANSCRIPTION_MODEL_OPENAI`, `AI_VISION_MODEL_OPENAI`.

### OpenAI voice replies

Off by default; not verified with a real key.

1. Configure an OpenAI key as above.
2. Set `AI_SPEECH_OPENAI_ENABLED=true`.
3. Optional: `AI_SPEECH_MODEL_OPENAI`, `AI_SPEECH_VOICE_OPENAI`.
4. Test with a voice reply on a test number. `integrations:check` only tests the key, not speech.

### Ollama (local / self-hosted)

Models: https://ollama.com/library. No key.

1. Install Ollama and pull a model on a host the app server can reach.
2. In the agent, choose Ollama and set **Endpoint URL** (default `http://localhost:11434/v1`; in Docker, `localhost` is the app container).
3. For localhost or private addresses set `AI_ALLOW_PRIVATE_HOSTS=true` (default only when `APP_ENV=local`). Keep it false on shared hosting.
4. Test: **Test connection**. `integrations:check ollama` only probes the default URL.

### Custom (OpenAI-compatible)

1. Get the base URL and key (if any) from your service.
2. In the agent, choose Custom, set **Endpoint URL**, **Model** and **API key**. Private hosts need `AI_ALLOW_PRIVATE_HOSTS=true`.
3. Test: **Test connection** (not covered by `integrations:check`).

## Embeddings and Qdrant

### Embeddings (business knowledge)

Only OpenAI and Mistral are used for hosted embeddings; without a key a built-in word matcher is used.

1. Order of preference: a key saved in one of the account's OpenAI/Mistral agents, then `OPENAI_API_KEY`, then `MISTRAL_API_KEY`.
2. Optional: `RAG_OPENAI_EMBEDDING_MODEL`, `RAG_MISTRAL_EMBEDDING_MODEL`.
3. Open **Business knowledge**, add content, and use **Re-index all** after changing the embedder.
4. Test: ask a sample question in the search box on that page.

### Qdrant (optional vector store)

Docs: https://qdrant.tech/documentation/cloud/cluster-access/. The default store is the app database.

1. Production Docker stack (`.docker/docker-compose.yml`): `docker compose --profile qdrant up -d`. Or create a managed cluster and copy its URL and API key.
2. Set `RAG_VECTOR_STORE=qdrant`, `QDRANT_URL`, `QDRANT_API_KEY` (if the server requires one). Optional: `QDRANT_COLLECTION` (default `sama_knowledge`).
3. Re-index knowledge.
4. Test: `php artisan integrations:check qdrant`. It is in the `services` group, so `integrations:check ai` does not include it. Without an API key the result is `reachable`.

## Calendars

Connections are made at **Sales operations** > calendar. Sync runs every 15 minutes (`calendar:sync`) and has **Sync now**. The code was exercised only against fakes: test with your own app first. An iCal read-only link on the same screen needs no setup.

### Google Calendar and Meet

Docs: https://developers.google.com/workspace/calendar/api/quickstart/js

Prerequisites: a Google account and a Google Cloud project.

1. In Google Cloud Console, create or select a project and enable the Google Calendar API.
2. Configure the OAuth consent screen with the scopes `openid`, `email`, `https://www.googleapis.com/auth/calendar.events`. While unpublished, add test users. Google may require app verification for public use (not verified).
3. Create an OAuth client ID of type Web application.
4. Authorized redirect URI: `APP_URL/sales-ops/calendar/callback/google`
5. Set `GOOGLE_CALENDAR_CLIENT_ID` and `GOOGLE_CALENDAR_CLIENT_SECRET`.
6. Click **Connect**; enable **Meeting link on bookings** for Meet links.
7. Test: **Sync now**, then check for a task with a due date in Google Calendar. `integrations:check google_calendar` only tests reachability.

### Microsoft Outlook and Teams

Docs: https://learn.microsoft.com/en-us/graph/auth-register-app-v2?view=graph-r

Prerequisites: a Microsoft Entra tenant with permission to register apps. Teams links use `teamsForBusiness`, so a work or school account with Teams is expected.

1. In the Microsoft Entra admin center, register an application. Choose supported account types to match the tenant setting below.
2. Add a Web redirect URI: `APP_URL/sales-ops/calendar/callback/microsoft`
3. Create a client secret and copy its value (not its ID). Note its expiry date.
4. Add delegated Microsoft Graph permissions `offline_access`, `User.Read`, `Calendars.ReadWrite`; grant admin consent if your tenant requires it.
5. Set `MICROSOFT_CALENDAR_CLIENT_ID` (application ID), `MICROSOFT_CALENDAR_CLIENT_SECRET`, `MICROSOFT_CALENDAR_TENANT` (`common` by default, or your tenant ID).
6. Click **Connect**; enable **Meeting link on bookings** for Teams links.
7. Test: **Sync now**. `integrations:check microsoft_graph` only tests reachability.

## ERP

### SAP Business One (Service Layer)

Vendor documentation URL: not verified. Exercised only against fakes: validate against a test company first.

Prerequisites: Service Layer reachable over the network from the app server, a valid TLS certificate, and a SAP user allowed to read items and business partners and create sales orders.

1. Ask your SAP administrator for the Service Layer address (the form example is `https://sap-host:50000`), the company database name, user and password.
2. In **Sales operations** > ERP, fill base URL (without `/b1s/v1`), CompanyDB, user and password, then connect. A login is tried immediately.
3. Use **Sync now** (also hourly, `erp:sync`). Items become products (price list 1); customers with a phone become contacts.
4. Won deals become orders if order push is on; the contact needs an ERP customer code and the deal needs items with synced SKUs.
5. Test: sync, check counts and any error shown, then push one test deal. No `.env` keys.

### Other ERPs

No other native connector exists (the connection type is `sap_b1`). Use **Outbound webhooks** (e.g. `order.created`, `deal.won`) and the REST API, directly or through an automation tool.

## Telephony

Any provider that can call a URL when a call ends (Twilio-style fields are accepted). Twilio docs: https://www.twilio.com/docs/usage/webhooks/voice-webhooks. Other providers such as Zenvia: setup not verified.

1. In **Sales operations** > calls, enable telephony and copy the **Webhook URL** (`APP_URL/api/webhooks/telephony/{user}` with a secret token).
2. In the provider, set it as the call status / end-of-call callback (POST, form or JSON). The token goes in `?token=` or the `X-Telephony-Token` header. For Twilio, the exact console location is not verified.
3. Fields read: `id`/`CallSid`/`call_id`, `direction`, `from`, `to`, `status`/`CallStatus`, `duration`/`CallDuration` (seconds), `started_at`, `recording_url` (https), `agent_email`.
4. Set **Call link** for click-to-call, containing `{phone}` and starting with `tel:`, `sip:`, `sips:`, `callto:` or `https://`.
5. Test: finish a call, or POST a sample to the webhook; expect `{"ok":true,"logged":true}` and the call in the list. No `.env` keys.

## Ad platforms

Screen: **Ad leads** (menu). It shows per-account webhook URLs, verify token and Google key. No `.env` keys for credentials.

### Meta lead ads

Docs: https://developers.facebook.com/docs/marketing-api/guides/lead-ads/retrieving

Prerequisites: a Meta app, a Facebook Page with a lead form, admin access to the Page. App review / permissions such as `leads_retrieval`: check Meta docs (not verified here).

1. Copy the Meta **Webhook URL** (`APP_URL/api/webhooks/ads/meta/{key}`) and **Verify token**.
2. In the Meta app dashboard, add Webhooks for the Page object, paste both, and subscribe to `leadgen`; also subscribe the Page to the app.
3. Paste the App secret (app settings) and a Page access token into the screen's secret fields. Empty fields keep stored values.
4. Tick the consent option only if your forms ask for marketing consent; save.
5. Test: send a test lead with Meta's lead testing tool and check the list. A 503 response means the lead could not be read and Meta should retry.

Graph address and version come from `FACEBOOK_GRAPH_URL` / `FACEBOOK_API_VERSION` (defaults normally suffice).

### Meta Conversions API

Docs: https://developers.facebook.com/documentation/ads-commerce/conversions-api/get-started

1. In Meta Events Manager, get the Pixel (dataset) ID and generate a Conversions API access token.
2. Enter the Pixel ID and CAPI token on the screen and tick **Report won deals to Meta**.
3. Won Meta leads are sent as `Purchase` every 10 minutes (`ads:conversions`), up to 3 attempts, only if closed within 7 days.
4. Test: win a deal from a non-test Meta lead, then check the **Conversion** column and Events Manager. This sends a real event.

### Google Ads lead form webhook

Docs: https://support.google.com/google-ads/answer/16729613 and https://developers.google.com/google-ads/webhook/docs/faq

1. Copy the Google **Webhook URL** (`APP_URL/api/webhooks/ads/google/{key}`) and **Key**.
2. In Google Ads, edit the lead form asset > webhook delivery, and paste both.
3. Test: use Google's send-test-data button. Test leads are listed as "(test)" and do not create contacts.

### Google Ads conversion CSV

1. On **Ad leads**, use **Download Google conversions (CSV)**: won, non-test leads with a click ID, closed in the last 90 days.
2. In Google Ads, create an import-from-clicks conversion action named like the CSV's conversion name (default `CRM sale`), then upload under conversion uploads.
3. Test: check the upload results in Google Ads. Click IDs require auto-tagging (not verified).

## Social publishing (Facebook Page and Instagram)

Uses the accounts connected under **Facebook** and **Instagram**. Docs: https://developers.facebook.com

1. In your Meta app, set up Messenger (Facebook) and/or Instagram API setup. Instagram needs a Business or Creator account.
2. Set `INSTAGRAM_APP_SECRET` and `INSTAGRAM_VERIFY_TOKEN` (your own random string); `FACEBOOK_APP_SECRET` and `FACEBOOK_VERIFY_TOKEN` default to them.
3. Webhook callbacks: `APP_URL/api/webhooks/facebook` and `APP_URL/api/webhooks/instagram`.
4. Generate the Page / Instagram access token in the dashboard and paste it in the matching screen.
5. Publishing needs content-publishing permissions beyond messaging; exact names and review requirements: not verified.
6. Test: in **Social posts**, schedule a post (this publishes publicly; Instagram requires an https image URL). `social:publish` runs every minute. Errors appear on the post.

## BrasilAPI

https://brasilapi.com.br. Public, no key, no `.env` setting. Used to fill company data from a CNPJ.

1. In **Companies**, enter a 14-digit CNPJ and run enrichment.
2. Test: `php artisan integrations:check brasilapi` (expects `reachable`).

## E-mail

### Outgoing system mail (SMTP)

For alerts, invoices and password reset.

1. Get SMTP host, port, user and password from your mail provider (use an app password where required).
2. Set `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`.
3. Publish SPF, DKIM and DMARC records as the provider instructs.
4. Test: request a password reset for a test account and check the inbox and logs.

### Mailbox channel (SMTP + inbound IMAP)

Inbound mail is polled over IMAP; there is no inbound mail webhook.

1. Open **Email** > **Connect a mailbox**. Gmail, Outlook and Yahoo need an app password. Some providers require OAuth and may reject password login (not verified).
2. Fill address, sender name and SMTP server, port, security, username, password.
3. For receiving, fill IMAP server, port, security; username/password default to SMTP's. Leave server empty for send-only.
4. Click **Test and connect**. Only mail arriving afterwards is imported (`email:fetch`, every minute by default).
5. Optional `.env`: `EMAIL_FETCH_CRON`, `EMAIL_MAX_PER_POLL`, `EMAIL_TIMEOUT`, `EMAIL_SMTP_PORTS`, `EMAIL_IMAP_PORTS`, `EMAIL_ALLOW_PRIVATE_HOSTS`, `EMAIL_AI_MAX_REPLIES_PER_DAY`.
6. Test: send a mail to the mailbox from another address and check the chat.

## Web Push

No third-party account. Requires https.

1. Run `php artisan webpush:keys`.
2. Copy the printed `WEBPUSH_VAPID_PRIVATE` line into `.env` (secret; changing it disconnects subscribed devices).
3. Optional: `WEBPUSH_SUBJECT` (a `mailto:` address; defaults to `MAIL_FROM_ADDRESS`).
4. Each user opens **Mobile app** > **Turn on notifications** (on iPhone, add to the home screen first).
5. Test: **Send a test**.

## Typebot

https://typebot.io (cloud or self-hosted). See also README "Typebot flows".

1. Self-hosted, production stack: set `TYPEBOT_DB_PASSWORD`, `TYPEBOT_ENCRYPTION_SECRET` (32 characters), `TYPEBOT_BUILDER_URL`, `TYPEBOT_VIEWER_URL`, `TYPEBOT_ADMIN_EMAIL`; open ports 8443/8444; `docker compose up -d`. Local: `./start-local.sh --typebot`.
2. Build and publish a bot; copy its public ID (Share > last part of the link).
3. In the **Typebot** screen, enter the viewer address and public ID, and save.
4. For human handover, add an HTTP request block: `POST {{handoff_url}}`.
5. Test: **Test the connection**.

## Outbound webhooks (Zapier, n8n, Make, own system)

1. In the receiving tool, create a "catch webhook" trigger and copy its URL (public https only).
2. In **Outbound webhooks**, add the URL and choose events (up to 10 endpoints).
3. Verify `X-Sama-Signature`: `sha256=` + HMAC-SHA256 of the raw body using the endpoint's secret.
4. Test: **Send test**, then check **Latest deliveries** (**Send again** to retry). Needs a queue worker.
