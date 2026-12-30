# Viber, VK, WeChat, MAX, RCS, SMS, LINE, Zalo, Allegro, Trendyol, Avito and Apple Messages

Generic "messenger driver" framework in `app/Services/Messengers`: one `MessengerDriver` per provider (`connect`, `register`, `send`, `webhook`), one webhook route `GET|POST /api/webhooks/messenger/{driver}/{instance}`, one inbound service (`MessengerInbound`) and one send branch in `SendChatMessageJob` / `SendAiReplyJob`.

| Channel | Credentials | Inbound security | Reply window | Webhook registration |
|---|---|---|---|---|
| Viber | bot token | `X-Viber-Content-Signature` (HMAC-SHA256 of body with the token) | none | automatic (`set_webhook`) |
| VK | community access token (messages) | `secret` field + `confirmation` code | none | automatic (Callback API server) |
| WeChat | AppID + AppSecret | SHA1 signature with the Token we generate | 48 h | manual: paste URL + token in the Official Account console (plaintext mode) |
| MAX | bot token | `X-Max-Bot-Api-Secret` | none | automatic (`POST /subscriptions`) |
| RCS (Infobip) | base URL + API key + sender | secret in the URL (`?s=`) | none | manual: inbound URL in the Infobip portal |

## How to connect
1. Set `APP_URL` to the public https domain.
2. *Channels > Viber, VK, WeChat, MAX, RCS*, fill the card of the channel and press Connect.
3. WeChat / RCS: copy the URL shown in the table to the provider console.

REST: `POST /api/v1/channels/messenger/{channel}` with `token` (+ `app_id` for WeChat; `base_url`, `sender` for RCS); list with `GET /api/v1/channels?channel=viber`; remove with `DELETE /api/v1/channels/{id}`. MCP: `connect_messenger_channel`, `list_channels`, `renew_channel_connection`, `remove_channel_account`.

## Provider requirements (checked December 2026)
- Viber: since 5 Feb 2024 new bots are only created on commercial terms (apply through Rakuten Viber).
- MAX: the API host is `platform-api2.max.ru`; the server must trust the Russian Ministry of Digital Development (Mintsifry) root certificate. Webhooks need https on port 443 with a trusted certificate.
- WeChat: customer service messages need a certified account; at most 5 replies within 48 h of the customer's message.
- LINE: enable "Use webhook" in the LINE Developers Console.
- Avito: Messenger API access depends on a paid Avito subscription (third-party source; confirm with Avito).

## Media
See README §51. Delivery mode per channel: Viber, Twilio, Telnyx and RCS fetch a temporary signed link to the file stored in MinIO; VK, MAX and WeChat get an upload of the bytes. WeChat refuses documents. Inbound files (Viber, VK, MAX, WeChat images, Twilio/Telnyx MMS) are saved to the same bucket. The REST send endpoint is the chat endpoint used for WhatsApp (`file` field), so MCP and API clients need nothing new.

## Limits
No inbound media on RCS, no groups, no campaigns, no typing indicator. Credentials are stored encrypted (`ext_token`, `ext_extra`).

## SMS (Twilio and Telnyx)

| Channel | Credentials | Inbound security | Webhook |
|---|---|---|---|
| `sms_twilio` | Account SID + Auth Token + sender (number or Messaging Service SID) | secret in URL + `X-Twilio-Signature` (HMAC-SHA1) | manual: number's "A message comes in" |
| `sms_telnyx` | API v2 key + sender number | secret in URL (`?s=`) | manual: messaging profile webhook |

Both use contact prefix `sm:` (E.164 number) and the channel name **sms**. Twilio was picked as the most popular API and Telnyx as the cheapest per segment (own network). Segmenting and carrier fees are billed by the provider; long replies are split by the carrier. Sender registration (10DLC, alphanumeric IDs, Brazil sender rules) is the customer's responsibility with the provider.

## LINE, Zalo, Allegro, Trendyol, Avito, Apple Messages for Business

| Channel (`key`) | Credentials (API / MCP field names) | How messages arrive | Reply window |
|---|---|---|---|
| LINE (`line`) | `token` (channel access token), `channel_secret` | webhook set automatically, `X-Line-Signature` checked | none (push messages count against the account's quota) |
| Zalo (`zalo`) | `app_id`, `app_secret`, `token` (OA refresh token), `oa_secret` | webhook pasted in the Zalo developer console, `X-ZEvent-Signature` checked | 7 days (free consultation messages: 48 h) |
| Allegro (`allegro`) | `client_id`, `client_secret`, `token` (refresh token with `allegro:api:messaging`) | polling every 5 minutes (`messengers:poll`) | none |
| Trendyol (`trendyol`) | `seller_id`, `token` (API key), `api_secret` | polling of customer questions; the reply answers the latest question (10-2000 characters) | the marketplace's deadline |
| Avito (`avito`) | `client_id`, `token` (client secret) | webhook set automatically, secret in the URL | none |
| Apple Messages (`apple`) | `base_url`, `token` (API key), `sender` (business id), through Infobip | inbound URL pasted in the Infobip portal, secret in the URL | only the customer can start |

**API (Sanctum):** `POST /api/v1/channels/messenger/{key}` to connect, `GET /api/v1/channels?channel={key}`, `GET /api/v1/conversations?channel={key}`, `POST /api/v1/conversations/{chat}/messages`, `POST /api/v1/channels/{id}/sync` (Allegro, Trendyol), `POST /api/v1/channels/{id}/renew`, `DELETE /api/v1/channels/{id}`.

**MCP tools:** `connect_messenger_channel`, `sync_messenger_channel`, `list_channels`, `list_conversations`, `send_conversation_message`, `renew_channel_connection`, `remove_channel_account`.

**Sign in instead of pasting a token (Allegro, Zalo):** at *Channels > LINE, Zalo, Viber and more* fill the app credentials and press *Sign in with ...*. First register `APP_URL/messengers/oauth/allegro/callback` or `.../zalo/callback` as the redirect URL in the provider app. The link is valid for 10 minutes, works once and only for the CRM user who created it. API: `POST /api/v1/channels/messenger/{allegro|zalo}/connect-url`; MCP: `get_messenger_connect_url` (open the returned link in a browser signed in to the CRM).

**Requirements:** a queue worker and the scheduler (polling). Zalo and Allegro refresh tokens work once: the system stores the new one each time, so do not reuse the same token elsewhere; if connecting fails after the token was spent, generate a new one.

**Limits:** text only (LINE also sends images), no campaigns. Approval by the provider may be required (Zalo Official Account, Apple through an approved provider, Allegro and Trendyol seller accounts).
