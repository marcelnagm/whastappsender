# Channel setup guide

One section per channel. "not verified" marks anything not confirmed in this repository or on the provider's pages (checked January 2027). Nothing here was tested against live accounts.

## Common setup

- `APP_URL` in `.env` must be your public **https** domain: webhook and OAuth URLs are built from it. Below, `APP_URL/...` means that value plus the path.
- After changing `.env`, run `php artisan config:clear` (or `config:cache` if you cache config).
- Keep a queue worker and the scheduler (`php artisan schedule:run` every minute) running.
- `php artisan integrations:check <name>` (or `channels` for all) checks DNS/firewall/TLS from this server. `reachable` means the host answered and **no key was tested**. Only `evolution` is checked with its key.
- Generic receive/send test: write to the account from a separate customer account, open the Chat screen, reply there. Replies outside a channel's reply window are refused.
- REST (Sanctum): `GET /api/v1/channels?channel=<key>`, `POST /api/v1/conversations/{chat}/messages`, `DELETE /api/v1/channels/{id}`.

## WhatsApp (Evolution API)

Site: https://doc.evolution-api.com/v2/en/env (environment) and https://doc.evolution-api.com/v2/en/configuration/webhooks

**Prerequisites:** a running Evolution API server (`docker-compose.yml` includes one) and a phone with WhatsApp.

1. In `.env` set `WHATSAPP_PROTOCOL`, `WHATSAPP_URL`, `WHATSAPP_PORT` to where the app reaches Evolution. With the bundled compose files use `WHATSAPP_URL=evolution-api` and `WHATSAPP_PORT=8080` (the port inside the Docker network).
2. Set `WHATSAPP_APIKEY` to a long random value you generate. It must equal Evolution's `AUTHENTICATION_API_KEY` (compose passes it through).
3. Set `EVOLUTION_WEBHOOK_SECRET` to another random value (the installer generates one). Without it the webhook answers 503.
4. On Evolution set `WEBHOOK_GLOBAL_ENABLED=true`, `WEBHOOK_GLOBAL_URL=APP_URL/api/webhook/whatsapp?secret=<EVOLUTION_WEBHOOK_SECRET>`, `WEBHOOK_GLOBAL_WEBHOOK_BY_EVENTS=false`. In `.docker/.env.docker`, replace the `CHANGE_ME_TO_EVOLUTION_WEBHOOK_SECRET` placeholder.
5. Enable events `MESSAGES_SET`, `MESSAGES_UPSERT`, `MESSAGES_UPDATE`, `SEND_MESSAGE`, `CONNECTION_UPDATE`, `CONTACTS_UPSERT` (variables `WEBHOOK_EVENTS_<NAME>=true`).
6. For the browser QR screen set `MIX_WHATSAPP_PUBLIC_URL`, `_PORT`, `_PROTOCOL` (rebuild the frontend assets afterwards).
7. In the app open the instances (numbers) screen, create an instance and scan the QR code with WhatsApp > Linked devices.

Optional: `WHATSAPP_CONTACT_TEST` (your number with country code), `WHATSAPP_AUTOSEND=true` to schedule the campaign queue.

**Test:** `php artisan integrations:check evolution` (expect `ok`). Message the number from another phone, then reply in the Chat.

## Telegram

Site: https://core.telegram.org/bots/tutorial

**Prerequisites:** a Telegram account; https `APP_URL`.

1. In Telegram open @BotFather, send `/newbot`, copy the token.
2. In the app open **Telegram** > Connect a bot, paste the token. The webhook `APP_URL/api/webhooks/telegram/{id}` and its secret are registered automatically (updates `message`, `edited_message`). API: `POST /api/v1/channels/telegram`.

No `.env` key is required (`TELEGRAM_API_URL` only for a self-hosted Bot API server).

**Test:** `integrations:check telegram`. Message the bot first (bots cannot start conversations), then reply in the Chat. "Register webhook again" repairs delivery after a domain change.

## Facebook Messenger

Site: https://developers.facebook.com/documentation/business-messaging/messenger-platform/get-started (apps: https://developers.facebook.com/docs/messenger-platform/create-an-app)

**Prerequisites:** Meta developer account, a Facebook Page you administer, https `APP_URL`.

1. Create a Meta app and add the Messenger product.
2. Copy the App Secret from the app's basic settings into `FACEBOOK_APP_SECRET`. Choose a random string for `FACEBOOK_VERIFY_TOKEN`. (Both fall back to the `INSTAGRAM_*` values.)
3. Messenger > Webhooks: callback URL `APP_URL/api/webhooks/facebook`, verify token as above; subscribe to `messages`, `message_echoes`, `message_reads`.
4. Messenger > Access tokens: add the Page and generate its Page access token.
5. In the app open **Facebook** > Connect an account, paste the token (the app subscribes the Page). API: `POST /api/v1/channels/facebook`.

Permissions: `pages_messaging` plus Meta App Review/advanced access to talk to people without a role on the app (exact permission set: not verified).

**Test:** `integrations:check facebook`. Send a message to the Page, reply in the Chat within 24 h.

## Instagram

Site: https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/messaging-api

**Prerequisites:** Instagram professional (Business or Creator) account, Meta app, https `APP_URL`.

1. In the Meta app add Instagram ("API setup with Instagram login").
2. Put the Instagram app secret in `INSTAGRAM_APP_SECRET` and a random string in `INSTAGRAM_VERIFY_TOKEN`.
3. Instagram > API setup > Webhooks: callback `APP_URL/api/webhooks/instagram`, the verify token; subscribe `messages`, `messaging_seen`.
4. Generate the account's access token there.
5. In the app open **Instagram** > Connect an account, paste the token. API: `POST /api/v1/channels/instagram`.

Permissions: `instagram_business_basic`, `instagram_business_manage_messages`; App Review for accounts without a role on the app (not verified).

**Test:** `integrations:check instagram`. DM the account from another one, reply within 24 h. "Renew connection" replaces an expired token.

## TikTok (Business Messaging)

Site: https://business-api.tiktok.com/portal/apps (third-party walkthrough: https://developers.chatwoot.com/self-hosted/configuration/features/integrations/tiktok)

**Prerequisites:** TikTok Business Account in an eligible region (not EEA, UK, Switzerland) that accepts messages from everyone; approved developer app; https `APP_URL`.

1. Register a developer app and apply for the Business Messaging API; wait for approval.
2. Enable the "TikTok Accounts" scope.
3. Set redirect URL `APP_URL/tiktok/callback` and webhook URL `APP_URL/api/webhooks/tiktok` in the app settings.
4. `.env`: `TIKTOK_APP_ID`, `TIKTOK_APP_SECRET`.
5. If the portal has no webhook field, run `php artisan tiktok:register-webhook` once.
6. In the app open **TikTok** > Connect with TikTok and authorize. API: `GET /api/v1/channels/tiktok/url`.

Endpoint paths in `config/tiktok.php` are not verified; override with `TIKTOK_PATH_*` if the portal differs. Keep the server clock synced (webhook timestamps are checked).

**Test:** `integrations:check tiktok`. Message the account first, reply within 48 h.

## LINE

Site: https://developers.line.biz/en/docs/messaging-api/getting-started/

**Prerequisites:** LINE Official Account with the Messaging API enabled; https `APP_URL`.

1. Create the Official Account and enable Messaging API as the page above describes.
2. In LINE Developers Console open the channel: copy the **Channel secret** and issue a **Channel access token**.
3. Enable **Use webhook**.
4. In the app open **LINE, Zalo, Viber and more** > LINE, fill "Channel access token" and "Channel secret", Connect. The webhook `APP_URL/api/webhooks/messenger/line/{id}` is set automatically. API: `POST /api/v1/channels/messenger/line` (`token`, `channel_secret`).

**Test:** `integrations:check line`. Add the account as a friend, send a message, reply. Replies are push messages and count against the account quota. Text and images only.

## VK

Site: https://dev.vk.ru/en/api/community-messages/getting-started

**Prerequisites:** a VK community you manage, with community messages enabled; https `APP_URL`.

1. Enable messages for the community.
2. In the community management settings, API section, create a community access token with messages and community management rights (menu labels and exact rights: not verified; community management is needed to add the Callback server).
3. In the app open **LINE, Zalo, Viber and more** > VK, paste it in "VK community access token", Connect. The app adds the Callback API server (`APP_URL/api/webhooks/messenger/vk/{id}`, title "SAMA"), its secret, the confirmation code and the `message_new` event (API 5.131). API: `POST /api/v1/channels/messenger/vk` (`token`).

**Test:** `integrations:check vk`. Write to the community from another user, reply in the Chat.

## MAX

Site: https://dev.max.ru/docs/chatbots/bots-create/create/ (profile: https://business.max.ru/self ; API: https://dev.max.ru/docs-api/)

**Prerequisites:** a Russian-resident organisation, sole proprietor or self-employed person registered on MAX for partners; https `APP_URL` on port 443 with a trusted certificate; the server must trust the Russian Mintsifry root certificate (the API host is `platform-api2.max.ru`).

1. In your partner profile open **Чат-боты** > **Создать**, fill logo, name, description.
2. Wait for moderation (up to 48 working hours).
3. Copy the bot token from the bot's management page.
4. In the app open **LINE, Zalo, Viber and more** > MAX, paste "MAX bot token", Connect. The app subscribes `APP_URL/api/webhooks/messenger/max/{id}` to `message_created` with a secret. API: `POST /api/v1/channels/messenger/max` (`token`).

**Test:** `integrations:check max` (a TLS failure usually means the root certificate is missing). Write to the bot, reply in the Chat.

## Viber

Site: https://developers.viber.com/docs/api/rest-bot-api/ (commercial model: https://help.viber.com/hc/en-us/articles/15383950711197)

**Prerequisites:** a bot on commercial terms (required for bots created since 5 February 2024; apply through Rakuten Viber); https `APP_URL`.

1. Apply for a bot as described in the commercial model FAQ.
2. Copy the bot authentication token.
3. In the app open **LINE, Zalo, Viber and more** > Viber, paste "Viber bot token", Connect. The app calls `set_webhook` with `APP_URL/api/webhooks/messenger/viber/{id}` (events `message`, `conversation_started`). API: `POST /api/v1/channels/messenger/viber` (`token`).

**Test:** `integrations:check viber`. Message the bot, reply in the Chat.

## Zalo

Site: https://developers.zalo.me/docs/official-account/webhook/tong-quan

**Prerequisites:** a Zalo Official Account (approval may be required), a Zalo app linked to it; https `APP_URL`.

1. Create the app in the Zalo developers site and link the Official Account. Note the app ID, app secret and **OA secret key**.
2. Register the redirect URL `APP_URL/messengers/oauth/zalo/callback`.
3. In the app open **LINE, Zalo, Viber and more** > Zalo. Fill "Zalo app ID", the app secret, "OA secret key (webhook signature)", then **Sign in with Zalo** (or paste an "OA refresh token" and Connect).
4. Copy the webhook URL shown in the account table (`APP_URL/api/webhooks/messenger/zalo/{id}`) into the app's webhook settings and enable the `user_send_*` events (e.g. `user_send_text`).

Console menu names and permission names: not verified. API: `POST /api/v1/channels/messenger/zalo` (`app_id`, `app_secret`, `token`, `oa_secret`). Refresh tokens are single-use: do not use the same one elsewhere.

**Test:** `integrations:check zalo`. Follow the OA, send a text, reply within 7 days (free consultation messages: 48 h).

## WeChat

Site: https://developers.weixin.qq.com/doc/subscription/en/guide/dev/push/

**Prerequisites:** a certified Official Account (needed for customer service messages); https `APP_URL` on port 443.

1. In the WeChat developer platform, open your Official Account and copy **AppID** and **AppSecret**.
2. If an IP allowlist is shown, add your server's IP (not verified).
3. In the app open **LINE, Zalo, Viber and more** > WeChat, fill "AppID" and "AppSecret", Connect.
4. The account table shows a **Webhook URL** (`APP_URL/api/webhooks/messenger/wechat/{id}`) and a **Token**. Paste both in the console (My Business > Official Account > Messaging and Event Pushing), encryption mode **plaintext** (the app does not decrypt the other modes).

API: `POST /api/v1/channels/messenger/wechat` (`app_id`, `token` = AppSecret).

**Test:** `integrations:check wechat`. Send a message to the account, reply within 48 h (max 5 replies). Images, voice and video only as attachments.

## Avito

Site: https://developers.avito.ru (not verified); API host `https://api.avito.ru`

**Prerequisites:** Avito business account with API access; Messenger API may require a paid subscription (third-party source, confirm with Avito); https `APP_URL`.

1. Get a **client ID** and **client secret** from Avito's API settings (location: not verified).
2. In the app open **LINE, Zalo, Viber and more** > Avito, fill "Avito client ID" and "Avito client secret", Connect. The webhook `APP_URL/api/webhooks/messenger/avito/{id}?s=...` is registered automatically. API: `POST /api/v1/channels/messenger/avito` (`client_id`, `token` = client secret).

**Test:** `integrations:check avito`. Write on one of your listings from another account, reply in the Chat.

## Allegro

Site: https://developer.allegro.pl/documentation

**Prerequisites:** Allegro seller account; a registered API application; https `APP_URL`; scheduler running.

1. Register an application (see the documentation above) with redirect URL `APP_URL/messengers/oauth/allegro/callback`. Copy **Client ID** and **Client secret**.
2. The application needs the `allegro:api:messaging` scope.
3. In the app open **LINE, Zalo, Viber and more** > Allegro, fill the client ID and secret, then **Sign in with Allegro** (or paste a "Refresh token" and Connect).

No webhook: messages are polled every 5 minutes (`php artisan messengers:poll`, or "Synchronize now"). API: `POST /api/v1/channels/messenger/allegro` (`client_id`, `client_secret`, `token`).

**Test:** `integrations:check allegro` (listed in the payments group; same host). Send a message from a buyer account, synchronize, reply.

## Trendyol

Site: https://developers.trendyol.com/v2.0/docs/authorization

**Prerequisites:** Trendyol seller account.

1. In the seller panel's integration information, copy **Seller ID**, **API Key** and **API Secret** (menu path: not verified).
2. In the app open **LINE, Zalo, Viber and more** > Trendyol, fill "Seller ID", "API key", "API secret", Connect. API: `POST /api/v1/channels/messenger/trendyol` (`seller_id`, `token`, `api_secret`).

No webhook: customer questions are polled every 5 minutes.

**Test:** `integrations:check trendyol`. Ask a question on a product, synchronize, answer with 10-2000 characters (within the marketplace deadline). A test question may not be possible without a live listing.

## Apple Messages for Business (via Infobip)

Site: https://www.infobip.com/docs/apple-messages-for-business/get-started.md ; Apple registration: https://register.apple.com/resources/messages/messaging-documentation/register-your-acct

**Prerequisites:** Apple Messages for Business account approved by Apple with Infobip as messaging service provider; Infobip account.

1. Register the business with Apple and select Infobip; note the **business ID**.
2. In Infobip copy your account **base URL** (`https://<subdomain>.api.infobip.com`) and create an **API key**.
3. In the app open **LINE, Zalo, Viber and more** > Apple Messages, fill base URL, "API key", "Apple business ID", Connect.
4. Copy the webhook URL shown (includes `?s=` secret) into Infobip as the inbound message URL (portal menu: not verified).

API: `POST /api/v1/channels/messenger/apple` (`base_url`, `token`, `sender`).

**Test:** no `integrations:check` target. Start the conversation from an Apple device (only the customer can), reply in the Chat.

## RCS (via Infobip)

Site: https://infobip.com/docs/rcs/get-started

**Prerequisites:** Infobip account with an approved RCS sender (carrier availability varies).

1. Register the RCS sender with Infobip.
2. Copy the account base URL and an API key.
3. In the app open **LINE, Zalo, Viber and more** > RCS, fill base URL, "API key", "RCS sender", Connect.
4. Paste the shown URL `APP_URL/api/webhooks/messenger/rcs/{id}?s=...` as the sender's inbound URL in Infobip.

API: `POST /api/v1/channels/messenger/rcs` (`base_url`, `token`, `sender`).

**Test:** no `integrations:check` target. Send from an RCS-capable phone, reply. Inbound media is not supported.

## SMS (Twilio)

Site: https://www.twilio.com/docs/messaging/quickstart ; number setup: https://help.twilio.com/articles/223136047-Configuring-Phone-Numbers-to-Receive-and-Respond-to-SMS-and-MMS-Messages

**Prerequisites:** Twilio account and an SMS-capable number (or Messaging Service); sender registration required in your country (e.g. US 10DLC).

1. From the Twilio Console copy **Account SID** and **Auth Token**.
2. Buy or choose a number.
3. In the app open **LINE, Zalo, Viber and more** > SMS (Twilio): SID, "Twilio Auth Token", sender (`+` E.164 number or Messaging Service SID), Connect.
4. On the number, set "A message comes in" to the URL shown (`APP_URL/api/webhooks/messenger/sms_twilio/{id}?s=...`), method POST. With a Messaging Service, set its inbound webhook instead (not verified).

API: `POST /api/v1/channels/messenger/sms_twilio` (`account_sid`, `token`, `from`).

**Test:** `integrations:check twilio`. Text the number, reply. `APP_URL` must match the configured URL exactly or the signature check fails. Trial-account limits apply.

## SMS (Telnyx)

Site: https://developers.telnyx.com/docs/messaging/messages/receive-message ; portal: https://portal.telnyx.com/#/app/messaging

**Prerequisites:** Telnyx account, SMS-capable number.

1. Create an API v2 key in the portal.
2. Create a messaging profile and assign the number to it.
3. In the app open **LINE, Zalo, Viber and more** > SMS (Telnyx): "Telnyx API key", "Sender number (+15551234567)", Connect.
4. Set the profile's inbound webhook URL to the shown `APP_URL/api/webhooks/messenger/sms_telnyx/{id}?s=...`.

API: `POST /api/v1/channels/messenger/sms_telnyx` (`token`, `from`).

**Test:** `integrations:check telnyx`. Text the number, reply.

## Website chat

No external provider. Site: your own.

1. In the app open **Website chat**, enter the site name, **Create chat widget**.
2. Set window title, color, welcome message, "Sites allowed to show it" (recommended), "Ask name and e-mail".
3. Paste the shown snippet (`<script src="APP_URL/w/{key}.js" async></script>`) before `</body>`.
4. Optional: create an AI agent and assign it to the widget.

No `.env` keys or external webhook (the visitor's browser polls).

**Test:** open the site, send a message, reply in the Chat; the answer appears in the widget. No `integrations:check` target.

## E-mail (your own mailbox)

**Prerequisites:** a mailbox with SMTP (and IMAP to receive). Gmail, Outlook and Yahoo need an app password (provider support for password login varies: not verified).

1. In the app open **Email** > Connect a mailbox.
2. Fill "Email address", "Sender name".
3. SMTP: server, port (25, 465, 587, 2525 allowed), security, username, password.
4. IMAP (optional): server, port (143, 993), security; blank username/password reuse SMTP.
5. **Test and connect**. Credentials are stored encrypted in the database. API: `POST /api/v1/channels/email`.

Optional `.env`: `EMAIL_FETCH_CRON`, `EMAIL_TIMEOUT`, `EMAIL_SMTP_PORTS`, `EMAIL_IMAP_PORTS`, `EMAIL_ALLOW_PRIVATE_HOSTS` (keep false on shared hosts). The `MAIL_*` keys are for system mail (alerts, password reset), not this channel.

**Test:** send to the mailbox from another address, wait for the scheduler (`php artisan email:fetch`), reply in the Chat. No `integrations:check` target.

## Related inbound integrations (not chat channels)

- **Ad leads (Meta and Google):** screen **Ad leads** shows the webhook URLs (`APP_URL/api/webhooks/ads/meta/{key}`, `.../ads/google/{key}`), the Meta verify token and the Google key. Meta sends the `leadgen` field. Provider-side steps: not verified.
- **Telephony call logs:** your provider posts finished calls to `APP_URL/api/webhooks/telephony/{userId}` with header `X-Telephony-Token` (or `?token=`). Read or change the settings with `GET`/`PUT /api/v1/telephony`. This logs calls; it does not send messages.
