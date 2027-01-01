# Payment gateways setup

Checked against the application code and, where linked, the providers' public pages (2027-01-01). "Not verified" means neither confirmed it; dashboard menu names change. Fees and approval rules: ask the provider.

## Common steps

1. Set `APP_URL` to a public `https://` address (webhook URLs are built from it) and `BILLING_ENABLED=true`. Run a queue worker: notifications are applied by a job.
2. Open **Admin > Payment gateway** (`/payment-gateway`), pick the provider tab, fill the fields, tick **Accept online payments** and the payment methods, **Save**.
3. Secrets are stored encrypted; a blank secret field keeps the stored value. **Generate** creates a random webhook secret (then Save).
4. **Test connection** checks the saved credentials (some providers only check them on the first payment, noted below).
5. Webhook URL: `APP_URL/api/webhooks/<provider>`, shown in the **Webhook** box. "`?secret=`" below means append `?secret=<Webhook secret field>`. Incoming calls appear under **Latest notifications**.
6. `php artisan integrations:check <name>` only checks network/TLS to the provider's **production** host. It sends no credentials, so `reachable` says nothing about keys or sandbox. `php artisan integrations:check payments` checks the whole group.

**Currencies.** Brazilian providers charge BRL only; Stripe and PayPal accept the invoice currency; the others accept their listed defaults (override with the **Currencies** field). Any currency other than the base (`BILLING_CURRENCY`, default BRL) is offered to customers only after its rate is set (`BILLING_RATE_<CODE>` in `.env`) and a ready gateway supports it. Pix is BRL only.

**Sandbox test (all providers).** With test credentials, subscribe to a paid plan with a test user, choose the provider at checkout and pay. Expected: the notification shows under **Latest notifications** and the invoice becomes paid. Brazilian providers, Stripe and PayPal ask for a valid CPF/CNPJ at checkout. Only provider-specific differences are listed below.

**Renewal.** Automatic card renewal: Mercado Pago, Stripe, PayPal. Automatic Pix code per renewal: the Pix providers. Regional providers (from Razorpay on): card/hosted page only, no automatic renewal.

## Asaas (`asaas`) - Brazil, BRL, Pix + card
- Site/docs: https://docs.asaas.com. Keys (production): https://www.asaas.com/customerApiAccessToken/index. Sandbox signup: https://sandbox.asaas.com/
- Prerequisites: Asaas account; the sandbox account is separate from production. Documents/approval: not verified. Payers need CPF/CNPJ.

1. Create the account(s) and generate an API key in that environment ([keys guide](https://docs.asaas.com/docs/chaves-de-api)). Put it in **API key**.
2. Tick **Test mode (sandbox)** for a sandbox key (app uses `api-sandbox.asaas.com`), untick for production.
3. **Webhook secret**: Generate, Save (32+ characters).
4. Asaas > Integrations > Webhooks: URL `APP_URL/api/webhooks/asaas` (no `?secret=`), **Auth token** = the same secret (sent as `asaas-access-token`), events `PAYMENT_CONFIRMED`, `PAYMENT_RECEIVED`.

- Test: create a sandbox charge at checkout, then confirm it in Asaas ([sandbox-only confirm payment](https://docs.asaas.com/reference/confirm-payment); test cards: [card testing](https://docs.asaas.com/docs/testando-pagamento-com-cart%C3%A3o-de-cr%C3%A9dito)). Expected: invoice paid.

## Efí (`efi`) - Brazil, BRL, Pix + card
- Site: https://sejaefi.com.br. Docs: https://dev.efipay.com.br
- Prerequisites: Efí digital account ([Pix credentials guide](https://dev.efipay.com.br/en/docs/api-pix/credenciais/)); a registered Pix key; documents: not verified. PHP must be able to read the certificate file.

1. Efí account > **API** > **Criar aplicação**: enable the Pix API (scopes including `cob.write`, `cob.read`, `webhook.write`, for both environments) and, for card, the Charges (Cobranças) API ([guide](https://dev.efipay.com.br/en/docs/api-cobrancas/credenciais/)).
2. Copy the Client_Id to **Client ID** and Client_Secret to **Client secret**. Production and sandbox have separate pairs; tick **Test mode (sandbox)** for the sandbox pair.
3. Pix: **API > My Certificates** > environment > New certificate; download it at once (not downloadable later). Convert: `openssl pkcs12 -in cert.p12 -out efi.pem -nodes`. Store outside the public folder; put the server path in **Certificate (.pem) path** and the receiving key in **Pix key**. Without both, only card is offered.
4. **Webhook secret**: Generate, Save.
5. Pix webhook: click **Register Pix webhook** (registers `APP_URL/api/webhooks/efi?secret=...` with `x-skip-mtls-checking`; Efí appends `/pix`, which the route accepts). Card: the URL is sent with each charge. No events to select.

- Test connection proves Client ID/secret, plus certificate if Pix is filled. Test: pay in sandbox (`pix-h` / `cobrancas-h` hosts). How the sandbox simulates payment: not verified, see Efí docs.

## AbacatePay (`abacatepay`) - Brazil, BRL, Pix + card
- Site: https://abacatepay.com. Docs: https://docs.abacatepay.com
- Prerequisites: AbacatePay account; documents/approval: not verified. Card minimum in the app: R$ 1.00.
- The app calls API **v1** (`api.abacatepay.com/v1`); check that your key works with v1.

1. In the dashboard create an API key (menu location: not verified) and put it in **API key**. There is one host: a dev-mode key creates test charges.
2. Tick **Test mode** if using a dev key (label only; the key decides).
3. **Webhook secret**: Generate, Save.
4. Register `APP_URL/api/webhooks/abacatepay?secret=<secret>` as a webhook. The app acts on events whose name contains `paid` or `completed`; enable the payment-paid ones (exact names: not verified).

- Test (Pix, dev key): create the charge at checkout, then `POST https://api.abacatepay.com/v1/pixQrCode/simulate-payment?id=<pix id>` with `Authorization: Bearer <your key>` ([reference](https://docs.abacatepay.com/api-reference/simular-pagamento)). The id is in **Latest notifications** or the AbacatePay dashboard.

## Stone / Pagar.me (`pagarme`) - Brazil, BRL, Pix + card
- Dashboard: https://dash.pagar.me. Docs: https://docs.pagar.me
- Prerequisites: Pagar.me (Stone) merchant account with Pix and checkout enabled; contract/documents: not verified. Payers need CPF/CNPJ.

1. In the Dashboard switch to test or live mode and copy the **secret** key ([keys](https://docs.pagar.me/docs/chaves-de-acesso)) into **Secret key**. No public key field. The app treats a key starting `sk_test` as test mode.
2. **Webhook secret**: Generate, Save.
3. Settings > Webhooks: URL `APP_URL/api/webhooks/pagarme?secret=<secret>`, events `order.paid`, `charge.paid`.

- Test: pay with a test key. Values that force approval: [card simulator](https://docs.pagar.me/docs/simulador-de-cart%C3%A3o-de-cr%C3%A9dito), [Pix/PSP simulator](https://docs.pagar.me/docs/simulador-psp).

## Stripe (`stripe`) - any currency enabled on the account, card + Pix
- Dashboard: https://dashboard.stripe.com/apikeys. Docs: https://docs.stripe.com
- Prerequisites: Stripe account in a supported country (activation documents: not verified); Pix must be enabled on the account (in Brazil, listed in the app as invite-only).

1. [API keys](https://docs.stripe.com/keys): copy the secret key into **Secret key**. The key decides test (`sk_test`) or live; no sandbox box.
2. Developers > Webhooks: add endpoint `APP_URL/api/webhooks/stripe` with `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `invoice.paid`, `invoice.payment_failed`, `customer.subscription.deleted`, `charge.refunded`, `charge.dispute.created`.
3. Paste that endpoint's signing secret into **Signing secret**. Required: without it every notification is rejected. Test and live have separate endpoints.
4. For the "Manage card" button: Settings > Billing > Customer portal, activate.

- Test: pay with card `4242 4242 4242 4242`, any future expiry and CVC ([testing](https://docs.stripe.com/testing)). Expected: invoice paid.

## PayPal (`paypal`) - card / PayPal wallet, no Pix
- Dashboard: https://developer.paypal.com/dashboard/applications. Docs: https://developer.paypal.com/api/rest
- Prerequisites: developer account for sandbox; PayPal **Business** account to go live or to test outside the US ([source](https://developer.paypal.com/api/rest)).

1. Dashboard > **Apps & Credentials**, Sandbox or Live: open/create a REST app. Client ID into **Client ID**, secret into **Client secret**.
2. Tick **Test mode (sandbox)** for sandbox credentials.
3. In the app > Webhooks add `APP_URL/api/webhooks/paypal` with `CHECKOUT.ORDER.APPROVED`, `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.SALE.COMPLETED`, `PAYMENT.SALE.REFUNDED`, `BILLING.SUBSCRIPTION.CANCELLED`, `BILLING.SUBSCRIPTION.SUSPENDED`, `BILLING.SUBSCRIPTION.EXPIRED`, `BILLING.SUBSCRIPTION.PAYMENT.FAILED`, `CUSTOMER.DISPUTE.CREATED`.
4. Copy the **Webhook ID** into **Webhook ID** (required: signatures are checked with it).

- Test: pay with the sandbox personal account (Testing Tools > Sandbox Accounts > View/Edit Account shows the login). Expected: invoice paid.

## PagBank (`pagbank`) - Brazil, BRL, Pix + card
- Site/docs: https://developer.pagbank.com.br. Account: https://minhaconta.pagbank.com.br
- Prerequisites: PagBank account; production API access/approval and documents: not verified.

1. Token ([guide](https://developer.pagbank.com.br/docs/token-de-autenticacao)): sandbox at https://portaldev.pagbank.com.br/ > **Tokens**; production at https://acesso.pagseguro.uol.com.br/ > Vendas > Integrações > Gerar Token. Put it in **Token**.
2. Tick **Test mode (sandbox)** for the sandbox token.
3. **Webhook secret**: Generate, Save. Nothing to register: the app sends the URL with `?secret=` on every order and checkout.

- Test: card with the [test cards](https://developer.pagbank.com.br/docs/cartoes-de-teste); Pix simulation in sandbox: not verified.

## Mercado Pago (`mercadopago`) - Brazil (app labels pt_BR and es), Pix + card
- Docs: https://www.mercadopago.com.br/developers. Panel: https://www.mercadopago.com.br/developers/panel
- Prerequisites: Mercado Pago seller account and an application under **Suas integrações**. Pix normally needs a Pix key on the account (not verified).

1. Open your application > **Credenciais**. Access Token into **Access token**, Public Key into **Public key** (without it only Pix is offered). A token starting `TEST-` is shown as test mode; no sandbox box.
2. Webhooks ([guide](https://www.mercadopago.com.br/developers/pt/docs/your-integrations/notifications/webhooks)): URL `APP_URL/api/webhooks/mercadopago` (production and test), topics `payment`, `subscription_authorized_payment`, `subscription_preapproval`.
3. Copy the webhook's secret signature into **Webhook secret (signature)** (blank = signatures are not checked).
4. Optional: **Name on the card statement** (max 22 characters).

- Test: Mercado Pago also supports test users (**Contas de teste**): a test seller uses *its* production credentials with a test buyer; do not mix real and test accounts. Pay with a [test card](https://www.mercadopago.com.br/developers/pt/docs/checkout-api-orders/integration-test/cards), holder name `APRO`. Expected: approved, invoice paid.

---

Regional providers below: card checkbox only (the provider's hosted page). Where **Test mode (sandbox)** does not switch hosts, the credentials decide the environment and the box only labels it. Webhook paths are `APP_URL/api/webhooks/<provider>`.

## Razorpay (`razorpay`) - India, INR
- Dashboard: https://dashboard.razorpay.com/app/keys. Docs: https://razorpay.com/docs/payments/payment-links/
- Prerequisites: Razorpay account. Test keys need no website; live keys need verified website details and an activated account ([source](https://razorpay.com/docs/payments/dashboard/account-settings/api-keys)). KYC documents: not verified.

1. Dashboard > Test or Live mode > Account & Settings > Websites & API keys > Generate Key. **Key ID** and **Key secret** into the fields of the same name.
2. Create a webhook: URL above, event `payment_link.paid`, a secret you generate in the app and paste in both places (**Webhook secret**). Use the same mode as the keys.

- Test: Test keys, pay with a [test card](https://razorpay.com/docs/payments/payments/test-card-details) or [test UPI ID](https://razorpay.com/docs/payments/payments/test-upi-details). Expected: invoice paid.

## Mollie (`mollie`) - Netherlands, Germany, France, Italy; EUR, USD, GBP, PLN, CZK, HUF, RON, JPY
- Dashboard: https://my.mollie.com/dashboard/developers/api-keys. Docs: https://docs.mollie.com
- Prerequisites: Mollie account; business verification for live ([go-live checklist](https://docs.mollie.com/docs/go-live-checklist); documents not verified). Methods must be enabled in Mollie.

1. Copy the Test or Live key into **API key**.
2. **Webhook secret**: Generate, Save. Nothing to register: the app sends the URL with `?secret=` on each payment (needs https).

- Test: test key, invoice in EUR; Mollie's test screen lets you choose the status `paid` ([testing](https://docs.mollie.com/reference/testing)).

## YooKassa (`yookassa`) - Russia, RUB
- Keys: https://yookassa.ru/my/merchant/integration/api-keys. Docs: https://yookassa.ru/developers
- Prerequisites: YooKassa account; live onboarding (business type, documents): not verified. A test store can be created without finishing registration: https://yookassa.ru/joinups?createTestShop=true

1. From the store settings copy the shop ID into **Shop ID** and the secret key into **Secret key** (test store has its own).
2. **Webhook secret**: Generate, Save. Register `APP_URL/api/webhooks/yookassa?secret=<secret>` for `payment.succeeded` ([notifications](https://yookassa.ru/developers/using-api/webhooks)).

- Test: test store, card `5555 5555 5555 4444`, any future expiry and CVC ([testing](https://yookassa.ru/developers/payment-acceptance/testing-and-going-live/testing)).

## Tap Payments (`tap`) - Saudi Arabia, UAE, Kuwait; SAR, AED, KWD, BHD, QAR, OMR, USD
- Dashboard: https://dashboard.tap.company. Docs: https://developers.tap.company
- Prerequisites: Tap merchant account; supported countries and documents: not verified.

1. Copy the test or live secret key ([test keys](https://developers.tap.company/reference/testing-keys)) into **Secret key**.
2. **Webhook secret**: Generate, Save. Nothing to register (URL sent with each charge). The app re-reads the charge from Tap before applying it.

- Test: test key, a card from [test cards](https://developers.tap.company/reference/testing-cards).

## PayTabs (`paytabs`) - Saudi Arabia, UAE, Egypt; SAR, AED, EGP, OMR, JOD, KWD, USD
- Dashboard: https://merchant.paytabs.com. Docs: https://support.paytabs.com
- Prerequisites: PayTabs merchant account in your region; documents: not verified.

1. Merchant Dashboard > Developers > API Keys ([guide](https://support.paytabs.com/en/support/solutions/articles/60000709773-authentication-integration-api-keys)): server key into **Server key**.
2. Profile ID (numeric) into **Profile ID**.
3. **API domain of your region**: the API host of your profile; empty = `secure.paytabs.com` (Saudi). A wrong region gives authentication errors. Take the host from PayTabs docs for your region.
4. **Webhook secret**: Generate, Save. Nothing to register.

- Test: use a test/demo profile and PayTabs test cards (numbers and how to get a test profile: not verified).

## Xendit (`xendit`) - Indonesia, IDR
- Dashboard: https://dashboard.xendit.co/settings/developers. Docs: https://docs.xendit.co
- Prerequisites: Xendit account; live activation documents: not verified.

1. Pick Test or Live (toggle, top left) and create a secret API key with permission to write invoices (money-in); put it in **Secret key**.
2. Settings > Webhook: set the **Invoices** (paid) URL to `APP_URL/api/webhooks/xendit` ([guide](https://help.xendit.co/hc/en-us/articles/360038048871-How-Do-I-Set-and-Update-The-Webhook-URL)).
3. On the same page, **View "Webhook Verification Token"**; paste into **Callback verification token**.

- Test: test key, open the invoice page and simulate the payment ([what test mode allows](https://help.xendit.co/hc/en-us/articles/360025424692-What-can-I-do-in-Test-Development-Mode); exact button: not verified).

## PayU (`payu`) - Poland, Czechia, Hungary, Romania; PLN, CZK, HUF, RON
- Production panel: https://secure.payu.com. Docs: https://developers.payu.com/europe/
- Prerequisites: PayU merchant account with a REST API POS; documents: not verified. Sandbox signup needs only an email: https://secure.snd.payu.com/cp/register?lang=en

1. From the POS configuration: POS ID into **POS ID**, OAuth `client_secret` into **Client secret**, second key (MD5) into **Second key (MD5)**. The app sends the POS ID as OAuth `client_id`, so they must match.
2. Tick **Test mode** for sandbox (`secure.snd.payu.com`). No webhook registration: `notifyUrl` is sent per order.

- Test: sandbox card `4444 3333 2222 1111` (positive authorization), expiry/CVV as listed on [Sandbox](https://developers.payu.com/europe/docs/testing/sandbox/), which also has public test POS keys.

## KOMOJU (`komoju`) - Japan, JPY
- Site: https://komoju.com. Docs: https://docs.komoju.com
- Prerequisites: KOMOJU merchant account; methods and documents: not verified.

1. Copy the test or live secret key ([where](https://en.komoju.com/help/252-what-and-where-is-the-secret-key/)) into **Secret key**.
2. Dashboard > Manage > Webhooks ([guide](https://docs.komoju.com/en/docs/introduction/core-concepts/webhooks)): URL `.../webhooks/komoju`, event `payment.captured`, secret generated in the app and pasted in both places (**Webhook secret**; signs `X-Komoju-Signature`).

- Test: test key, values from [test inputs](https://docs.komoju.com/en/docs/development/testing/testing-inputs).

## PayTR (`paytr`) - Turkey; TRY, USD, EUR
- Panel: https://www.paytr.com/magaza. Docs: https://dev.paytr.com
- Prerequisites: approved PayTR store; documents and foreign-currency activation: not verified.

1. Panel > **BİLGİ** (Information) page: merchant_id into **Merchant ID**, merchant_key into **Merchant key**, merchant_salt into **Merchant salt**.
2. Tick **Test mode** for test transactions (sends `test_mode=1`).
3. In the panel set the notification URL (Bildirim URL) to `.../webhooks/paytr`, no `?secret=` (signed with key and salt). The app replies `OK`.

- Credentials are checked only on the first payment. Test: test mode, card from PayTR's "Test Card Information" page in [dev.paytr.com](https://dev.paytr.com/en/iframe-api/iframe-api-1-adim) docs. The server's public IP must reach PayTR's token API.

## VNPAY (`vnpay`) - Vietnam, VND
- Sandbox registration: https://sandbox.vnpayment.vn/devreg/. Docs: https://sandbox.vnpayment.vn/apis/
- Prerequisites: merchant contract with VNPAY for production; documents: not verified.

1. From the registration/merchant data: TMN code into **TMN code**, hash secret into **Hash secret**. **Webhook secret** is not used (IPN is checked with the hash secret).
2. Tick **Test mode** for sandbox (unticked goes to `pay.vnpay.vn`).
3. Have `.../webhooks/vnpay` set as IPN URL (GET) in the VNPAY merchant portal (self-service vs. request to VNPAY: not verified).

- Credentials are checked only on the first payment. Test: NCB card `9704198526191432198`, name `NGUYEN VAN A`, issue date `07/15`, OTP `123456` ([demo](https://sandbox.vnpayment.vn/apis/vnpay-demo/)).

## SSLCOMMERZ (`sslcommerz`) - Bangladesh, BDT
- Panel: https://merchant.sslcommerz.com. Docs: https://developer.sslcommerz.com/doc/v4/
- Sandbox signup: https://developer.sslcommerz.com/registration/. Live: https://signup.sslcommerz.com/register (documents: not verified).

1. Store ID into **Store ID**, store password (the API one) into **Store password**.
2. Tick **Test mode** for sandbox.
3. **Webhook secret**: Generate, Save. The app sends `ipn_url` per payment; you may also set the IPN URL in the panel (include `?secret=`). The live server may need IP allow-listing.

- Test: VISA `4111111111111111`, exp `12/26` as published (may have expired; check the docs), CVV `111`, OTP `111111` or `123456`.

## Barion (`barion`) - Hungary; HUF, EUR, CZK
- Live: https://secure.barion.com. Sandbox: https://secure.test.barion.com. Docs: https://docs.barion.com
- Prerequisites: Barion wallet and an approved shop. Sandbox is separate, needs no identity check and approves shops automatically ([sandbox](https://docs.barion.com/Sandbox)); live [shop approval](https://docs.barion.com/Going_live).

1. [Create a shop](https://docs.barion.com/Creating_a_shop); copy its POSKey into **POSKey**.
2. **E-mail of the Barion account that receives the money**: the wallet e-mail of the same environment.
3. Tick **Test mode** for sandbox. **Webhook secret**: Generate, Save (callback URL sent per payment).

- Test: card `4444 8888 8888 5559`, any future expiry and CVC (declined: `4444 8888 8888 3331`).

## Viva.com (`viva`) - Greece, EUR
- Live: https://www.vivapayments.com. Demo signup: https://demo.vivapayments.com/en/signup. Docs: https://developer.viva.com
- Prerequisites: Viva merchant account; documents: not verified. Other currencies the app can encode: GBP, PLN, CZK, HUF, RON (add in **Currencies**).

1. Get Smart Checkout [client credentials](https://developer.viva.com/getting-started/find-your-account-credentials/client-smart-checkout-credentials/) into **Client ID** and **Client secret**. Optional: **Payment source code** of your checkout source.
2. Tick **Test mode** for demo.
3. Obtain the webhook verification key for your account (method: not verified, see Viva's webhook docs), paste into **Webhook verification key**, **Save first**: Viva's **Verify** does a GET and the app answers with that key.
4. Settings > API Access > Webhooks > Create Webhook: URL `.../webhooks/viva`, Verify, event **Transaction Payment Created**, Active ([guide](https://developer.viva.com/webhooks-for-payments/transaction-payment-created/)).

- Test: demo account, card from [test cards](https://developer.viva.com/integration-reference/test-cards-and-environments/).

## LiqPay (`liqpay`) - Ukraine; UAH, USD, EUR
- Cabinet: https://www.liqpay.ua/admin/business. Docs: https://www.liqpay.ua/en/doc
- Prerequisites: LiqPay business account ([how to start](https://www.liqpay.ua/en/information/instructions/how_to_start)); documents: not verified.

1. Public key into **Public key**, private key into **Private key**. Test keys start with `sandbox_`.
2. With test keys, tick **Test mode**, otherwise `sandbox` payments are not accepted as paid.
3. No registration or webhook secret needed: `server_url` is sent per payment and signed with the private key.

- Test: card `4242 4242 4242 4242`, any future expiry and CVV ([testing](https://www.liqpay.ua/en/doc/api/testing)).

## Antom / Alipay (`antom`) - China; CNY, USD, EUR, HKD
- Dashboard: https://dashboard.antom.com. Docs: https://docs.antom.com
- Prerequisites: Antom merchant account with Alipay (`ALIPAY_CN`) enabled; eligible countries and documents: not verified.

1. Create an RSA key pair, register your public key in Antom and get your Client ID ([signing](https://docs.antom.com/ac/ams/digital_signature); menu path: not verified). **Client ID** and **RSA private key** (PEM or bare base64, PKCS#8).
2. **Antom public key (verifies notifications)**: Antom's key. If empty, set **Webhook secret** (Generate, Save).
3. **API host of your region**: empty = `open-sea-global.alipay.com`. **Settlement currency**: empty = USD.
4. Tick **Test mode** for [sandbox](https://docs.antom.com/ac/ref/sandbox) (uses `/ams/sandbox/...` paths). The notification URL is sent per payment.

- Test: sandbox payment per the sandbox page (test wallet steps: not verified).

## Safepay (`safepay`) - Pakistan, PKR
- Site: https://getsafepay.com. Sandbox dashboard: https://sandbox.api.getsafepay.com/dashboard/login. Docs: https://safepay-docs.netlify.app
- Prerequisites: Safepay merchant account (the [sandbox account](https://safepay.helpscoutdocs.com/article/56-is-my-sandbox-account-different-from-my-production-account) is separate); documents: not verified.

1. Dashboard > Developers ([keys](https://safepay-docs.netlify.app/developers/safepay/api-keys)): public API key into **API key**, private secret into **Secret key** (required by the form; checkout calls use the API key).
2. Developers > Endpoints: add `.../webhooks/safepay`, subscribe to `payment.succeeded`, **View shared secret** and paste into **Webhook shared secret**. Required: notifications are rejected without it, and payment is confirmed only from this signed webhook.
3. Tick **Test mode** for sandbox.

- Test: card from [dummy cards](https://safepay.helpscoutdocs.com/article/41-dummy-card-information).
