# Viber, VK, WeChat, MAX and RCS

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

## Media
See README §51. Delivery mode per channel: Viber, Twilio, Telnyx and RCS fetch a temporary signed link to the file stored in MinIO; VK, MAX and WeChat get an upload of the bytes. WeChat refuses documents. Inbound files (Viber, VK, MAX, WeChat images, Twilio/Telnyx MMS) are saved to the same bucket. The REST send endpoint is the chat endpoint used for WhatsApp (`file` field), so MCP and API clients need nothing new.

## Limits
No inbound media on RCS, no groups, no campaigns, no typing indicator. MAX and Infobip calls were written from public SDK knowledge and not verified against live documentation: validate with a real account. Credentials are stored encrypted (`ext_token`, `ext_extra`).

## SMS (Twilio and Telnyx)

| Channel | Credentials | Inbound security | Webhook |
|---|---|---|---|
| `sms_twilio` | Account SID + Auth Token + sender (number or Messaging Service SID) | secret in URL + `X-Twilio-Signature` (HMAC-SHA1) | manual: number's "A message comes in" |
| `sms_telnyx` | API v2 key + sender number | secret in URL (`?s=`) | manual: messaging profile webhook |

Both use contact prefix `sm:` (E.164 number) and the channel name **sms**. Twilio was picked as the most popular API and Telnyx as the cheapest per segment (own network). Segmenting and carrier fees are billed by the provider; long replies are split by the carrier. Sender registration (10DLC, alphanumeric IDs, Brazil sender rules) is the customer's responsibility with the provider.
