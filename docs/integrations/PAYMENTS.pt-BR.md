# Configuração dos gateways de pagamento

Verificado em relação ao código da aplicação e, quando há links, às páginas públicas dos provedores (2027-01-01). "Não verificado" significa que nada confirmou o ponto; os nomes dos menus do painel mudam. Taxas e regras de aprovação: consulte o provedor.

## Passos comuns

1. Defina `APP_URL` como um endereço público `https://` (as URLs de webhook são construídas a partir dele) e `BILLING_ENABLED=true`. Execute um worker de fila: as notificações são aplicadas por um job.
2. Abra **Admin > Payment gateway** (`/payment-gateway`), escolha a aba do provedor, preencha os campos, marque **Accept online payments** e os métodos de pagamento, e clique em **Save**.
3. Os segredos são armazenados criptografados; um campo de segredo em branco mantém o valor armazenado. **Generate** cria um segredo de webhook aleatório (depois clique em **Save**).
4. **Test connection** verifica as credenciais salvas (alguns provedores só as verificam no primeiro pagamento, indicado abaixo).
5. URL do webhook: `APP_URL/api/webhooks/<provider>`, exibida na caixa **Webhook**. "`?secret=`" abaixo significa acrescentar `?secret=<campo Webhook secret>`. As chamadas recebidas aparecem em **Latest notifications**.
6. `php artisan integrations:check <name>` apenas verifica a conectividade de rede/TLS com o host de **produção** do provedor. Ele não envia credenciais, então `reachable` não diz nada sobre chaves ou sandbox. `php artisan integrations:check payments` verifica o grupo inteiro.

**Moedas.** Os provedores brasileiros cobram apenas em BRL; Stripe e PayPal aceitam a moeda da fatura; os demais aceitam os padrões listados deles (substitua pelo campo **Currencies**). Qualquer moeda diferente da base (`BILLING_CURRENCY`, padrão BRL) só é oferecida aos clientes depois que sua taxa for definida (`BILLING_RATE_<CODE>` no `.env`) e um gateway pronto a suporte. Pix aceita apenas BRL.

**Teste em sandbox (todos os provedores).** Com credenciais de teste, assine um plano pago com um usuário de teste, escolha o provedor no checkout e pague. Esperado: a notificação aparece em **Latest notifications** e a fatura fica paga. Os provedores brasileiros, Stripe e PayPal pedem um CPF/CNPJ válido no checkout. Apenas as diferenças específicas de cada provedor estão listadas abaixo.

**Renovação.** Renovação automática com cartão: Mercado Pago, Stripe, PayPal. Código Pix automático a cada renovação: os provedores Pix. Provedores regionais (a partir do Razorpay): somente cartão/página hospedada, sem renovação automática.

## Asaas (`asaas`) - Brasil, BRL, Pix + cartão
- Site/docs: https://docs.asaas.com. Chaves (produção): https://www.asaas.com/customerApiAccessToken/index. Cadastro no sandbox: https://sandbox.asaas.com/
- Pré-requisitos: conta no Asaas; a conta de sandbox é separada da de produção. Documentos/aprovação: não verificado. Os pagadores precisam de CPF/CNPJ.

1. Crie a(s) conta(s) e gere uma chave de API nesse ambiente ([guia de chaves](https://docs.asaas.com/docs/chaves-de-api)). Coloque-a em **API key**.
2. Marque **Test mode (sandbox)** para uma chave de sandbox (o app usa `api-sandbox.asaas.com`); desmarque para produção.
3. **Webhook secret**: Generate, depois Save (32+ caracteres).
4. Asaas > Integrations > Webhooks: URL `APP_URL/api/webhooks/asaas` (sem `?secret=`), **Auth token** = o mesmo segredo (enviado como `asaas-access-token`), eventos `PAYMENT_CONFIRMED`, `PAYMENT_RECEIVED`.

- Teste: crie uma cobrança de sandbox no checkout e depois confirme-a no Asaas ([confirmar pagamento, somente sandbox](https://docs.asaas.com/reference/confirm-payment); cartões de teste: [teste com cartão](https://docs.asaas.com/docs/testando-pagamento-com-cart%C3%A3o-de-cr%C3%A9dito)). Esperado: fatura paga.

## Efí (`efi`) - Brasil, BRL, Pix + cartão
- Site: https://sejaefi.com.br. Docs: https://dev.efipay.com.br
- Pré-requisitos: conta digital Efí ([guia de credenciais Pix](https://dev.efipay.com.br/en/docs/api-pix/credenciais/)); uma chave Pix cadastrada; documentos: não verificado. O PHP precisa conseguir ler o arquivo do certificado.

1. Conta Efí > **API** > **Criar aplicação**: habilite a API Pix (escopos incluindo `cob.write`, `cob.read`, `webhook.write`, para os dois ambientes) e, para cartão, a API de Cobranças (Charges) ([guia](https://dev.efipay.com.br/en/docs/api-cobrancas/credenciais/)).
2. Copie o Client_Id para **Client ID** e o Client_Secret para **Client secret**. Produção e sandbox têm pares separados; marque **Test mode (sandbox)** para o par de sandbox.
3. Pix: **API > My Certificates** > ambiente > New certificate; baixe-o imediatamente (não é possível baixar depois). Converta: `openssl pkcs12 -in cert.p12 -out efi.pem -nodes`. Guarde-o fora da pasta pública; coloque o caminho no servidor em **Certificate (.pem) path** e a chave de recebimento em **Pix key**. Sem os dois, só o cartão é oferecido.
4. **Webhook secret**: Generate, depois Save.
5. Webhook Pix: clique em **Register Pix webhook** (registra `APP_URL/api/webhooks/efi?secret=...` com `x-skip-mtls-checking`; a Efí acrescenta `/pix`, que a rota aceita). Cartão: a URL é enviada com cada cobrança. Não há eventos para selecionar.

- O teste de conexão comprova Client ID/secret, além do certificado se Pix estiver preenchido. Teste: pague em sandbox (hosts `pix-h` / `cobrancas-h`). Como o sandbox simula o pagamento: não verificado, veja a documentação da Efí.

## AbacatePay (`abacatepay`) - Brasil, BRL, Pix + cartão
- Site: https://abacatepay.com. Docs: https://docs.abacatepay.com
- Pré-requisitos: conta no AbacatePay; documentos/aprovação: não verificado. Valor mínimo de cartão no app: R$ 1,00.
- O app chama a API **v1** (`api.abacatepay.com/v1`); verifique se sua chave funciona com a v1.

1. No painel, crie uma chave de API (local no menu: não verificado) e coloque-a em **API key**. Há um único host: uma chave em modo dev cria cobranças de teste.
2. Marque **Test mode** se usar uma chave dev (apenas rótulo; a chave decide).
3. **Webhook secret**: Generate, depois Save.
4. Registre `APP_URL/api/webhooks/abacatepay?secret=<secret>` como webhook. O app age em eventos cujo nome contém `paid` ou `completed`; habilite os de pagamento confirmado (nomes exatos: não verificado).

- Teste (Pix, chave dev): crie a cobrança no checkout e depois `POST https://api.abacatepay.com/v1/pixQrCode/simulate-payment?id=<pix id>` com `Authorization: Bearer <your key>` ([referência](https://docs.abacatepay.com/api-reference/simular-pagamento)). O id está em **Latest notifications** ou no painel do AbacatePay.

## Stone / Pagar.me (`pagarme`) - Brasil, BRL, Pix + cartão
- Dashboard: https://dash.pagar.me. Docs: https://docs.pagar.me
- Pré-requisitos: conta de lojista Pagar.me (Stone) com Pix e checkout habilitados; contrato/documentos: não verificado. Os pagadores precisam de CPF/CNPJ.

1. No Dashboard, alterne para modo de teste ou produção e copie a chave **secret** ([chaves](https://docs.pagar.me/docs/chaves-de-acesso)) para **Secret key**. Não há campo de chave pública. O app trata uma chave que começa com `sk_test` como modo de teste.
2. **Webhook secret**: Generate, depois Save.
3. Settings > Webhooks: URL `APP_URL/api/webhooks/pagarme?secret=<secret>`, eventos `order.paid`, `charge.paid`.

- Teste: pague com uma chave de teste. Valores que forçam aprovação: [simulador de cartão](https://docs.pagar.me/docs/simulador-de-cart%C3%A3o-de-cr%C3%A9dito), [simulador Pix/PSP](https://docs.pagar.me/docs/simulador-psp).

## Stripe (`stripe`) - qualquer moeda habilitada na conta, cartão + Pix
- Dashboard: https://dashboard.stripe.com/apikeys. Docs: https://docs.stripe.com
- Pré-requisitos: conta Stripe em um país suportado (documentos de ativação: não verificado); o Pix precisa estar habilitado na conta (no Brasil, listado no app como somente por convite).

1. [Chaves de API](https://docs.stripe.com/keys): copie a chave secreta para **Secret key**. A chave decide se é teste (`sk_test`) ou produção; não há caixa de sandbox.
2. Developers > Webhooks: adicione o endpoint `APP_URL/api/webhooks/stripe` com `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `invoice.paid`, `invoice.payment_failed`, `customer.subscription.deleted`, `charge.refunded`, `charge.dispute.created`.
3. Cole o signing secret desse endpoint em **Signing secret**. Obrigatório: sem ele, toda notificação é rejeitada. Teste e produção têm endpoints separados.
4. Para o botão "Manage card": Settings > Billing > Customer portal, ative.

- Teste: pague com o cartão `4242 4242 4242 4242`, qualquer validade futura e CVC ([testes](https://docs.stripe.com/testing)). Esperado: fatura paga.

## PayPal (`paypal`) - cartão / carteira PayPal, sem Pix
- Dashboard: https://developer.paypal.com/dashboard/applications. Docs: https://developer.paypal.com/api/rest
- Pré-requisitos: conta de desenvolvedor para sandbox; conta PayPal **Business** para ir a produção ou testar fora dos EUA ([fonte](https://developer.paypal.com/api/rest)).

1. Dashboard > **Apps & Credentials**, Sandbox ou Live: abra ou crie um app REST. Client ID em **Client ID**, secret em **Client secret**.
2. Marque **Test mode (sandbox)** para credenciais de sandbox.
3. No app > Webhooks, adicione `APP_URL/api/webhooks/paypal` com `CHECKOUT.ORDER.APPROVED`, `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.SALE.COMPLETED`, `PAYMENT.SALE.REFUNDED`, `BILLING.SUBSCRIPTION.CANCELLED`, `BILLING.SUBSCRIPTION.SUSPENDED`, `BILLING.SUBSCRIPTION.EXPIRED`, `BILLING.SUBSCRIPTION.PAYMENT.FAILED`, `CUSTOMER.DISPUTE.CREATED`.
4. Copie o **Webhook ID** para **Webhook ID** (obrigatório: as assinaturas são verificadas com ele).

- Teste: pague com a conta pessoal de sandbox (Testing Tools > Sandbox Accounts > View/Edit Account mostra o login). Esperado: fatura paga.

## PagBank (`pagbank`) - Brasil, BRL, Pix + cartão
- Site/docs: https://developer.pagbank.com.br. Conta: https://minhaconta.pagbank.com.br
- Pré-requisitos: conta PagBank; acesso à API de produção/aprovação e documentos: não verificado.

1. Token ([guia](https://developer.pagbank.com.br/docs/token-de-autenticacao)): sandbox em https://portaldev.pagbank.com.br/ > **Tokens**; produção em https://acesso.pagseguro.uol.com.br/ > Vendas > Integrações > Gerar Token. Coloque-o em **Token**.
2. Marque **Test mode (sandbox)** para o token de sandbox.
3. **Webhook secret**: Generate, depois Save. Nada a registrar: o app envia a URL com `?secret=` em cada pedido e checkout.

- Teste: cartão com os [cartões de teste](https://developer.pagbank.com.br/docs/cartoes-de-teste); simulação de Pix no sandbox: não verificado.

## Mercado Pago (`mercadopago`) - Brasil (o app rotula pt_BR e es), Pix + cartão
- Docs: https://www.mercadopago.com.br/developers. Painel: https://www.mercadopago.com.br/developers/panel
- Pré-requisitos: conta de vendedor do Mercado Pago e uma aplicação em **Suas integrações**. O Pix normalmente exige uma chave Pix na conta (não verificado).

1. Abra sua aplicação > **Credenciais**. Access Token em **Access token**, Public Key em **Public key** (sem ela, só o Pix é oferecido). Um token que começa com `TEST-` é exibido como modo de teste; não há caixa de sandbox.
2. Webhooks ([guia](https://www.mercadopago.com.br/developers/pt/docs/your-integrations/notifications/webhooks)): URL `APP_URL/api/webhooks/mercadopago` (produção e teste), tópicos `payment`, `subscription_authorized_payment`, `subscription_preapproval`.
3. Copie a assinatura secreta do webhook para **Webhook secret (signature)** (em branco = as assinaturas não são verificadas).
4. Opcional: **Name on the card statement** (máx. 22 caracteres).

- Teste: o Mercado Pago também oferece usuários de teste (**Contas de teste**): um vendedor de teste usa *suas* credenciais de produção com um comprador de teste; não misture contas reais e de teste. Pague com um [cartão de teste](https://www.mercadopago.com.br/developers/pt/docs/checkout-api-orders/integration-test/cards), nome do titular `APRO`. Esperado: aprovado, fatura paga.

---

Provedores regionais abaixo: somente a caixa de cartão (a página hospedada do provedor). Quando **Test mode (sandbox)** não troca os hosts, as credenciais decidem o ambiente e a caixa apenas o rotula. Os caminhos de webhook são `APP_URL/api/webhooks/<provider>`.

## Razorpay (`razorpay`) - Índia, INR
- Dashboard: https://dashboard.razorpay.com/app/keys. Docs: https://razorpay.com/docs/payments/payment-links/
- Pré-requisitos: conta Razorpay. Chaves de teste não precisam de site; chaves de produção exigem dados verificados do site e conta ativada ([fonte](https://razorpay.com/docs/payments/dashboard/account-settings/api-keys)). Documentos de KYC: não verificado.

1. Dashboard > modo Test ou Live > Account & Settings > Websites & API keys > Generate Key. **Key ID** e **Key secret** nos campos de mesmo nome.
2. Crie um webhook: URL acima, evento `payment_link.paid`, um segredo que você gera no app e cola nos dois lugares (**Webhook secret**). Use o mesmo modo das chaves.

- Teste: chaves de teste, pague com um [cartão de teste](https://razorpay.com/docs/payments/payments/test-card-details) ou [ID UPI de teste](https://razorpay.com/docs/payments/payments/test-upi-details). Esperado: fatura paga.

## Mollie (`mollie`) - Países Baixos, Alemanha, França, Itália; EUR, USD, GBP, PLN, CZK, HUF, RON, JPY
- Dashboard: https://my.mollie.com/dashboard/developers/api-keys. Docs: https://docs.mollie.com
- Pré-requisitos: conta Mollie; verificação da empresa para produção ([checklist para ir ao ar](https://docs.mollie.com/docs/go-live-checklist); documentos não verificados). Os métodos precisam estar habilitados no Mollie.

1. Copie a chave de Test ou de Live para **API key**.
2. **Webhook secret**: Generate, depois Save. Nada a registrar: o app envia a URL com `?secret=` em cada pagamento (exige https).

- Teste: chave de teste, fatura em EUR; a tela de teste do Mollie permite escolher o status `paid` ([testes](https://docs.mollie.com/reference/testing)).

## YooKassa (`yookassa`) - Rússia, RUB
- Chaves: https://yookassa.ru/my/merchant/integration/api-keys. Docs: https://yookassa.ru/developers
- Pré-requisitos: conta YooKassa; onboarding de produção (tipo de empresa, documentos): não verificado. Uma loja de teste pode ser criada sem concluir o cadastro: https://yookassa.ru/joinups?createTestShop=true

1. Nas configurações da loja, copie o ID da loja para **Shop ID** e a chave secreta para **Secret key** (a loja de teste tem as suas próprias).
2. **Webhook secret**: Generate, depois Save. Registre `APP_URL/api/webhooks/yookassa?secret=<secret>` para `payment.succeeded` ([notificações](https://yookassa.ru/developers/using-api/webhooks)).

- Teste: loja de teste, cartão `5555 5555 5555 4444`, qualquer validade futura e CVC ([testes](https://yookassa.ru/developers/payment-acceptance/testing-and-going-live/testing)).

## Tap Payments (`tap`) - Arábia Saudita, Emirados Árabes Unidos, Kuwait; SAR, AED, KWD, BHD, QAR, OMR, USD
- Dashboard: https://dashboard.tap.company. Docs: https://developers.tap.company
- Pré-requisitos: conta de lojista Tap; países suportados e documentos: não verificado.

1. Copie a chave secreta de teste ou de produção ([chaves de teste](https://developers.tap.company/reference/testing-keys)) para **Secret key**.
2. **Webhook secret**: Generate, depois Save. Nada a registrar (URL enviada com cada cobrança). O app relê a cobrança na Tap antes de aplicá-la.

- Teste: chave de teste, com um cartão de [cartões de teste](https://developers.tap.company/reference/testing-cards).

## PayTabs (`paytabs`) - Arábia Saudita, Emirados Árabes Unidos, Egito; SAR, AED, EGP, OMR, JOD, KWD, USD
- Dashboard: https://merchant.paytabs.com. Docs: https://support.paytabs.com
- Pré-requisitos: conta de lojista PayTabs na sua região; documentos: não verificado.

1. Merchant Dashboard > Developers > API Keys ([guia](https://support.paytabs.com/en/support/solutions/articles/60000709773-authentication-integration-api-keys)): chave de servidor em **Server key**.
2. Profile ID (numérico) em **Profile ID**.
3. **API domain of your region**: o host de API do seu perfil; vazio = `secure.paytabs.com` (Arábia Saudita). Uma região errada gera erros de autenticação. Obtenha o host nos docs da PayTabs para a sua região.
4. **Webhook secret**: Generate, depois Save. Nada a registrar.

- Teste: use um perfil de teste/demo e os cartões de teste da PayTabs (números e como obter um perfil de teste: não verificado).

## Xendit (`xendit`) - Indonésia, IDR
- Dashboard: https://dashboard.xendit.co/settings/developers. Docs: https://docs.xendit.co
- Pré-requisitos: conta Xendit; documentos de ativação para produção: não verificado.

1. Escolha Test ou Live (alternador, canto superior esquerdo) e crie uma chave de API secreta com permissão para gravar faturas (money-in); coloque-a em **Secret key**.
2. Settings > Webhook: defina a URL de **Invoices** (paid) como `APP_URL/api/webhooks/xendit` ([guia](https://help.xendit.co/hc/en-us/articles/360038048871-How-Do-I-Set-and-Update-The-Webhook-URL)).
3. Na mesma página, **View "Webhook Verification Token"**; cole em **Callback verification token**.

- Teste: chave de teste, abra a página da fatura e simule o pagamento ([o que o modo de teste permite](https://help.xendit.co/hc/en-us/articles/360025424692-What-can-I-do-in-Test-Development-Mode); botão exato: não verificado).

## PayU (`payu`) - Polônia, Tchéquia, Hungria, Romênia; PLN, CZK, HUF, RON
- Painel de produção: https://secure.payu.com. Docs: https://developers.payu.com/europe/
- Pré-requisitos: conta de lojista PayU com um POS de API REST; documentos: não verificado. O cadastro no sandbox exige apenas um e-mail: https://secure.snd.payu.com/cp/register?lang=en

1. Na configuração do POS: POS ID em **POS ID**, `client_secret` do OAuth em **Client secret**, segunda chave (MD5) em **Second key (MD5)**. O app envia o POS ID como `client_id` do OAuth, então eles devem coincidir.
2. Marque **Test mode** para o sandbox (`secure.snd.payu.com`). Não há registro de webhook: o `notifyUrl` é enviado por pedido.

- Teste: cartão de sandbox `4444 3333 2222 1111` (autorização positiva), validade/CVV conforme listado em [Sandbox](https://developers.payu.com/europe/docs/testing/sandbox/), que também tem chaves POS de teste públicas.

## KOMOJU (`komoju`) - Japão, JPY
- Site: https://komoju.com. Docs: https://docs.komoju.com
- Pré-requisitos: conta de lojista KOMOJU; métodos e documentos: não verificado.

1. Copie a chave secreta de teste ou de produção ([onde fica](https://en.komoju.com/help/252-what-and-where-is-the-secret-key/)) para **Secret key**.
2. Dashboard > Manage > Webhooks ([guia](https://docs.komoju.com/en/docs/introduction/core-concepts/webhooks)): URL `.../webhooks/komoju`, evento `payment.captured`, segredo gerado no app e colado nos dois lugares (**Webhook secret**; assina `X-Komoju-Signature`).

- Teste: chave de teste, valores de [entradas de teste](https://docs.komoju.com/en/docs/development/testing/testing-inputs).

## PayTR (`paytr`) - Turquia; TRY, USD, EUR
- Painel: https://www.paytr.com/magaza. Docs: https://dev.paytr.com
- Pré-requisitos: loja PayTR aprovada; documentos e ativação de moeda estrangeira: não verificado.

1. Painel > página **BİLGİ** (Informação): merchant_id em **Merchant ID**, merchant_key em **Merchant key**, merchant_salt em **Merchant salt**.
2. Marque **Test mode** para transações de teste (envia `test_mode=1`).
3. No painel, defina a URL de notificação (Bildirim URL) como `.../webhooks/paytr`, sem `?secret=` (assinado com key e salt). O app responde `OK`.

- As credenciais só são verificadas no primeiro pagamento. Teste: modo de teste, cartão da página "Test Card Information" da documentação da PayTR em [dev.paytr.com](https://dev.paytr.com/en/iframe-api/iframe-api-1-adim). O IP público do servidor precisa alcançar a API de token da PayTR.

## VNPAY (`vnpay`) - Vietnã, VND
- Cadastro no sandbox: https://sandbox.vnpayment.vn/devreg/. Docs: https://sandbox.vnpayment.vn/apis/
- Pré-requisitos: contrato de lojista com a VNPAY para produção; documentos: não verificado.

1. Dos dados de cadastro/lojista: código TMN em **TMN code**, hash secret em **Hash secret**. **Webhook secret** não é usado (o IPN é verificado com o hash secret).
2. Marque **Test mode** para sandbox (desmarcado vai para `pay.vnpay.vn`).
3. Defina `.../webhooks/vnpay` como URL de IPN (GET) no portal de lojista da VNPAY (autoatendimento vs. solicitação à VNPAY: não verificado).

- As credenciais só são verificadas no primeiro pagamento. Teste: cartão NCB `9704198526191432198`, nome `NGUYEN VAN A`, data de emissão `07/15`, OTP `123456` ([demo](https://sandbox.vnpayment.vn/apis/vnpay-demo/)).

## SSLCOMMERZ (`sslcommerz`) - Bangladesh, BDT
- Painel: https://merchant.sslcommerz.com. Docs: https://developer.sslcommerz.com/doc/v4/
- Cadastro no sandbox: https://developer.sslcommerz.com/registration/. Produção: https://signup.sslcommerz.com/register (documentos: não verificado).

1. Store ID em **Store ID**, senha da loja (a da API) em **Store password**.
2. Marque **Test mode** para sandbox.
3. **Webhook secret**: Generate, depois Save. O app envia `ipn_url` por pagamento; você também pode definir a URL de IPN no painel (inclua `?secret=`). O servidor de produção pode precisar de liberação de IP (allow-listing).

- Teste: VISA `4111111111111111`, validade `12/26` conforme publicado (pode ter expirado; confira a documentação), CVV `111`, OTP `111111` ou `123456`.

## Barion (`barion`) - Hungria; HUF, EUR, CZK
- Produção: https://secure.barion.com. Sandbox: https://secure.test.barion.com. Docs: https://docs.barion.com
- Pré-requisitos: carteira Barion e uma loja aprovada. O sandbox é separado, não exige verificação de identidade e aprova lojas automaticamente ([sandbox](https://docs.barion.com/Sandbox)); para produção, [aprovação da loja](https://docs.barion.com/Going_live).

1. [Crie uma loja](https://docs.barion.com/Creating_a_shop); copie seu POSKey para **POSKey**.
2. **E-mail of the Barion account that receives the money**: o e-mail da carteira do mesmo ambiente.
3. Marque **Test mode** para sandbox. **Webhook secret**: Generate, depois Save (URL de callback enviada por pagamento).

- Teste: cartão `4444 8888 8888 5559`, qualquer validade futura e CVC (recusado: `4444 8888 8888 3331`).

## Viva.com (`viva`) - Grécia, EUR
- Produção: https://www.vivapayments.com. Cadastro demo: https://demo.vivapayments.com/en/signup. Docs: https://developer.viva.com
- Pré-requisitos: conta de lojista Viva; documentos: não verificado. Outras moedas que o app consegue codificar: GBP, PLN, CZK, HUF, RON (adicione em **Currencies**).

1. Obtenha as [credenciais de cliente do Smart Checkout](https://developer.viva.com/getting-started/find-your-account-credentials/client-smart-checkout-credentials/) para **Client ID** e **Client secret**. Opcional: **Payment source code** da sua fonte de checkout.
2. Marque **Test mode** para demo.
3. Obtenha a chave de verificação de webhook da sua conta (método: não verificado, veja a documentação de webhooks da Viva), cole em **Webhook verification key** e clique primeiro em **Save**: o **Verify** da Viva faz um GET e o app responde com essa chave.
4. Settings > API Access > Webhooks > Create Webhook: URL `.../webhooks/viva`, Verify, evento **Transaction Payment Created**, Active ([guia](https://developer.viva.com/webhooks-for-payments/transaction-payment-created/)).

- Teste: conta demo, cartão de [cartões de teste](https://developer.viva.com/integration-reference/test-cards-and-environments/).

## LiqPay (`liqpay`) - Ucrânia; UAH, USD, EUR
- Cabinet: https://www.liqpay.ua/admin/business. Docs: https://www.liqpay.ua/en/doc
- Pré-requisitos: conta empresarial LiqPay ([como começar](https://www.liqpay.ua/en/information/instructions/how_to_start)); documentos: não verificado.

1. Chave pública em **Public key**, chave privada em **Private key**. Chaves de teste começam com `sandbox_`.
2. Com chaves de teste, marque **Test mode**; caso contrário, pagamentos `sandbox` não são aceitos como pagos.
3. Não é preciso cadastro nem webhook secret: `server_url` é enviado por pagamento e assinado com a chave privada.

- Teste: cartão `4242 4242 4242 4242`, qualquer validade futura e CVV ([testes](https://www.liqpay.ua/en/doc/api/testing)).

## Antom / Alipay (`antom`) - China; CNY, USD, EUR, HKD
- Dashboard: https://dashboard.antom.com. Docs: https://docs.antom.com
- Pré-requisitos: conta de lojista Antom com Alipay (`ALIPAY_CN`) habilitado; países elegíveis e documentos: não verificado.

1. Crie um par de chaves RSA, registre sua chave pública na Antom e obtenha seu Client ID ([assinatura digital](https://docs.antom.com/ac/ams/digital_signature); caminho no menu: não verificado). **Client ID** e **RSA private key** (PEM ou base64 puro, PKCS#8).
2. **Antom public key (verifies notifications)**: a chave da Antom. Se estiver vazia, defina **Webhook secret** (Generate, depois Save).
3. **API host of your region**: vazio = `open-sea-global.alipay.com`. **Settlement currency**: vazio = USD.
4. Marque **Test mode** para o [sandbox](https://docs.antom.com/ac/ref/sandbox) (usa os caminhos `/ams/sandbox/...`). A URL de notificação é enviada por pagamento.

- Teste: pagamento de sandbox conforme a página do sandbox (etapas da carteira de teste: não verificado).

## Safepay (`safepay`) - Paquistão, PKR
- Site: https://getsafepay.com. Painel sandbox: https://sandbox.api.getsafepay.com/dashboard/login. Docs: https://safepay-docs.netlify.app
- Pré-requisitos: conta de lojista Safepay (a [conta sandbox](https://safepay.helpscoutdocs.com/article/56-is-my-sandbox-account-different-from-my-production-account) é separada); documentos: não verificado.

1. Dashboard > Developers ([chaves](https://safepay-docs.netlify.app/developers/safepay/api-keys)): chave de API pública em **API key**, segredo privado em **Secret key** (exigido pelo formulário; as chamadas de checkout usam a chave de API).
2. Developers > Endpoints: adicione `.../webhooks/safepay`, assine `payment.succeeded`, **View shared secret** e cole em **Webhook shared secret**. Obrigatório: as notificações são rejeitadas sem ele, e o pagamento só é confirmado por esse webhook assinado.
3. Marque **Test mode** para sandbox.

- Teste: cartão da [informação de cartões fictícios](https://safepay.helpscoutdocs.com/article/41-dummy-card-information).
