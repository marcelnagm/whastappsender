# Guia de configuração dos canais

Uma seção por canal. "não verificado" marca tudo que não foi confirmado neste repositório nem nas páginas do provedor (verificado em janeiro de 2027). Nada aqui foi testado com contas reais.

## Configuração comum

- `APP_URL` no `.env` deve ser o seu domínio público **https**: as URLs de webhook e OAuth são construídas a partir dele. Abaixo, `APP_URL/...` significa esse valor mais o caminho.
- Depois de alterar o `.env`, execute `php artisan config:clear` (ou `config:cache` se você usa cache de configuração).
- Mantenha um worker de fila e o agendador (`php artisan schedule:run` a cada minuto) em execução.
- `php artisan integrations:check <name>` (ou `channels` para todos) verifica DNS/firewall/TLS a partir deste servidor. `reachable` significa que o host respondeu e **nenhuma chave foi testada**. Apenas `evolution` é verificado com a sua chave.
- Teste geral de recebimento e envio: escreva para a conta a partir de uma conta de cliente separada, abra a tela Chat e responda por lá. Respostas fora da janela de resposta de um canal são recusadas.
- REST (Sanctum): `GET /api/v1/channels?channel=<key>`, `POST /api/v1/conversations/{chat}/messages`, `DELETE /api/v1/channels/{id}`.

## WhatsApp (Evolution API)

Site: https://doc.evolution-api.com/v2/en/env (ambiente) e https://doc.evolution-api.com/v2/en/configuration/webhooks

**Pré-requisitos:** um servidor Evolution API em execução (o `docker-compose.yml` inclui um) e um telefone com WhatsApp.

1. No `.env`, defina `WHATSAPP_PROTOCOL`, `WHATSAPP_URL` e `WHATSAPP_PORT` apontando para onde o app alcança o Evolution. Com os arquivos compose incluídos, use `WHATSAPP_URL=evolution-api` e `WHATSAPP_PORT=8080` (a porta dentro da rede Docker).
2. Defina `WHATSAPP_APIKEY` com um valor longo e aleatório que você gera. Ele deve ser igual a `AUTHENTICATION_API_KEY` do Evolution (o compose o repassa).
3. Defina `EVOLUTION_WEBHOOK_SECRET` com outro valor aleatório (o instalador gera um). Sem ele, o webhook responde 503.
4. No Evolution, defina `WEBHOOK_GLOBAL_ENABLED=true`, `WEBHOOK_GLOBAL_URL=APP_URL/api/webhook/whatsapp?secret=<EVOLUTION_WEBHOOK_SECRET>` e `WEBHOOK_GLOBAL_WEBHOOK_BY_EVENTS=false`. Em `.docker/.env.docker`, substitua o placeholder `CHANGE_ME_TO_EVOLUTION_WEBHOOK_SECRET`.
5. Ative os eventos `MESSAGES_SET`, `MESSAGES_UPSERT`, `MESSAGES_UPDATE`, `SEND_MESSAGE`, `CONNECTION_UPDATE`, `CONTACTS_UPSERT` (variáveis `WEBHOOK_EVENTS_<NAME>=true`).
6. Para a tela de QR no navegador, defina `MIX_WHATSAPP_PUBLIC_URL`, `_PORT` e `_PROTOCOL` (depois, recompile os assets do frontend).
7. No app, abra a tela de instâncias (números), crie uma instância e escaneie o QR code em WhatsApp > Aparelhos conectados.

Opcional: `WHATSAPP_CONTACT_TEST` (seu número com código do país) e `WHATSAPP_AUTOSEND=true` para agendar a fila de campanhas.

**Teste:** `php artisan integrations:check evolution` (esperado: `ok`). Envie mensagem para o número a partir de outro telefone e depois responda no Chat.

## Telegram

Site: https://core.telegram.org/bots/tutorial

**Pré-requisitos:** uma conta no Telegram; `APP_URL` em https.

1. No Telegram, abra o @BotFather, envie `/newbot` e copie o token.
2. No app, abra **Telegram** > Connect a bot e cole o token. O webhook `APP_URL/api/webhooks/telegram/{id}` e o seu segredo são registrados automaticamente (atualizações `message`, `edited_message`). API: `POST /api/v1/channels/telegram`.

Nenhuma chave do `.env` é obrigatória (`TELEGRAM_API_URL` só é necessária para um servidor Bot API self-hosted).

**Teste:** `integrations:check telegram`. Envie mensagem para o bot primeiro (bots não podem iniciar conversas) e depois responda no Chat. "Register webhook again" corrige a entrega após uma mudança de domínio.

## Facebook Messenger

Site: https://developers.facebook.com/documentation/business-messaging/messenger-platform/get-started (apps: https://developers.facebook.com/docs/messenger-platform/create-an-app)

**Pré-requisitos:** conta de desenvolvedor na Meta, uma Página do Facebook que você administra, `APP_URL` em https.

1. Crie um app na Meta e adicione o produto Messenger.
2. Copie o App Secret das configurações básicas do app para `FACEBOOK_APP_SECRET`. Escolha uma string aleatória para `FACEBOOK_VERIFY_TOKEN`. (Ambos usam como fallback os valores `INSTAGRAM_*`.)
3. Messenger > Webhooks: URL de callback `APP_URL/api/webhooks/facebook` e verify token como acima; assine `messages`, `message_echoes` e `message_reads`.
4. Messenger > Access tokens: adicione a Página e gere o Page access token dela.
5. No app, abra **Facebook** > Connect an account e cole o token (o app assina a Página). API: `POST /api/v1/channels/facebook`.

Permissões: `pages_messaging`, além do App Review da Meta ou acesso avançado para conversar com pessoas sem função no app (conjunto exato de permissões: não verificado).

**Teste:** `integrations:check facebook`. Envie uma mensagem para a Página e responda no Chat em até 24 h.

## Instagram

Site: https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/messaging-api

**Pré-requisitos:** conta profissional do Instagram (Business ou Creator), app na Meta, `APP_URL` em https.

1. No app da Meta, adicione o Instagram ("API setup with Instagram login").
2. Coloque o app secret do Instagram em `INSTAGRAM_APP_SECRET` e uma string aleatória em `INSTAGRAM_VERIFY_TOKEN`.
3. Instagram > API setup > Webhooks: callback `APP_URL/api/webhooks/instagram` e o verify token; assine `messages` e `messaging_seen`.
4. Gere ali o access token da conta.
5. No app, abra **Instagram** > Connect an account e cole o token. API: `POST /api/v1/channels/instagram`.

Permissões: `instagram_business_basic` e `instagram_business_manage_messages`; App Review para contas sem função no app (não verificado).

**Teste:** `integrations:check instagram`. Envie DM para a conta a partir de outra conta e responda em até 24 h. "Renew connection" substitui um token expirado.

## TikTok (Business Messaging)

Site: https://business-api.tiktok.com/portal/apps (passo a passo de terceiros: https://developers.chatwoot.com/self-hosted/configuration/features/integrations/tiktok)

**Pré-requisitos:** conta TikTok Business em região elegível (não EEE, Reino Unido ou Suíça) que aceite mensagens de qualquer pessoa; app de desenvolvedor aprovado; `APP_URL` em https.

1. Registre um app de desenvolvedor e solicite a Business Messaging API; aguarde a aprovação.
2. Ative o escopo "TikTok Accounts".
3. Defina a URL de redirecionamento `APP_URL/tiktok/callback` e a URL de webhook `APP_URL/api/webhooks/tiktok` nas configurações do app.
4. No `.env`: `TIKTOK_APP_ID`, `TIKTOK_APP_SECRET`.
5. Se o portal não tiver campo de webhook, execute `php artisan tiktok:register-webhook` uma vez.
6. No app, abra **TikTok** > Connect with TikTok e autorize. API: `GET /api/v1/channels/tiktok/url`.

Os caminhos de endpoint em `config/tiktok.php` são não verificados; sobrescreva-os com `TIKTOK_PATH_*` se o portal for diferente. Mantenha o relógio do servidor sincronizado (os timestamps dos webhooks são verificados).

**Teste:** `integrations:check tiktok`. Envie mensagem para a conta primeiro e responda em até 48 h.

## LINE

Site: https://developers.line.biz/en/docs/messaging-api/getting-started/

**Pré-requisitos:** conta oficial do LINE com a Messaging API ativada; `APP_URL` em https.

1. Crie a conta oficial e ative a Messaging API como descrito na página acima.
2. No LINE Developers Console, abra o canal: copie o **Channel secret** e emita um **Channel access token**.
3. Ative **Use webhook**.
4. No app, abra **LINE, Zalo, Viber and more** > LINE, preencha "Channel access token" e "Channel secret" e clique em Connect. O webhook `APP_URL/api/webhooks/messenger/line/{id}` é definido automaticamente. API: `POST /api/v1/channels/messenger/line` (`token`, `channel_secret`).

**Teste:** `integrations:check line`. Adicione a conta como amigo, envie uma mensagem e responda. As respostas são mensagens push e contam na cota da conta. Apenas texto e imagens.

## VK

Site: https://dev.vk.ru/en/api/community-messages/getting-started

**Pré-requisitos:** uma comunidade VK que você gerencia, com mensagens de comunidade ativadas; `APP_URL` em https.

1. Ative as mensagens para a comunidade.
2. Nas configurações de gerenciamento da comunidade, seção API, crie um token de acesso da comunidade com direitos de mensagens e de gerenciamento da comunidade (nomes exatos dos menus e dos direitos: não verificado; o gerenciamento da comunidade é necessário para adicionar o servidor Callback).
3. No app, abra **LINE, Zalo, Viber and more** > VK, cole o token em "VK community access token" e clique em Connect. O app adiciona o servidor Callback API (`APP_URL/api/webhooks/messenger/vk/{id}`, título "SAMA"), o seu segredo, o código de confirmação e o evento `message_new` (API 5.131). API: `POST /api/v1/channels/messenger/vk` (`token`).

**Teste:** `integrations:check vk`. Escreva para a comunidade a partir de outro usuário e responda no Chat.

## MAX

Site: https://dev.max.ru/docs/chatbots/bots-create/create/ (perfil: https://business.max.ru/self ; API: https://dev.max.ru/docs-api/)

**Pré-requisitos:** organização com residência na Rússia, empresário individual ou autônomo registrado na MAX para parceiros; `APP_URL` em https na porta 443 com certificado confiável; o servidor deve confiar no certificado raiz do Mintsifry russo (o host da API é `platform-api2.max.ru`).

1. No seu perfil de parceiro, abra **Чат-боты** > **Создать** e preencha logo, nome e descrição.
2. Aguarde a moderação (até 48 horas úteis).
3. Copie o token do bot na página de gerenciamento do bot.
4. No app, abra **LINE, Zalo, Viber and more** > MAX, cole o token em "MAX bot token" e clique em Connect. O app assina `APP_URL/api/webhooks/messenger/max/{id}` para `message_created` com um segredo. API: `POST /api/v1/channels/messenger/max` (`token`).

**Teste:** `integrations:check max` (uma falha de TLS geralmente significa que o certificado raiz está ausente). Escreva para o bot e responda no Chat.

## Viber

Site: https://developers.viber.com/docs/api/rest-bot-api/ (modelo comercial: https://help.viber.com/hc/en-us/articles/15383950711197)

**Pré-requisitos:** um bot com termos comerciais (obrigatório para bots criados desde 5 de fevereiro de 2024; solicite pela Rakuten Viber); `APP_URL` em https.

1. Solicite um bot conforme descrito no FAQ do modelo comercial.
2. Copie o token de autenticação do bot.
3. No app, abra **LINE, Zalo, Viber and more** > Viber, cole o token em "Viber bot token" e clique em Connect. O app chama `set_webhook` com `APP_URL/api/webhooks/messenger/viber/{id}` (eventos `message` e `conversation_started`). API: `POST /api/v1/channels/messenger/viber` (`token`).

**Teste:** `integrations:check viber`. Envie mensagem para o bot e responda no Chat.

## Zalo

Site: https://developers.zalo.me/docs/official-account/webhook/tong-quan

**Pré-requisitos:** uma Conta Oficial do Zalo (pode exigir aprovação) e um app do Zalo vinculado a ela; `APP_URL` em https.

1. Crie o app no site de desenvolvedores do Zalo e vincule a Conta Oficial. Anote o app ID, o app secret e a **OA secret key**.
2. Registre a URL de redirecionamento `APP_URL/messengers/oauth/zalo/callback`.
3. No app, abra **LINE, Zalo, Viber and more** > Zalo. Preencha "Zalo app ID", o app secret e "OA secret key (webhook signature)", depois clique em **Sign in with Zalo** (ou cole um "OA refresh token" e clique em Connect).
4. Copie a URL de webhook exibida na tabela de contas (`APP_URL/api/webhooks/messenger/zalo/{id}`) para as configurações de webhook do app e ative os eventos `user_send_*` (por exemplo, `user_send_text`).

Nomes dos menus do console e das permissões: não verificado. API: `POST /api/v1/channels/messenger/zalo` (`app_id`, `app_secret`, `token`, `oa_secret`). Refresh tokens são de uso único: não use o mesmo token em outro lugar.

**Teste:** `integrations:check zalo`. Siga a OA, envie um texto e responda em até 7 dias (mensagens gratuitas de consultoria: 48 h).

## WeChat

Site: https://developers.weixin.qq.com/doc/subscription/en/guide/dev/push/

**Pré-requisitos:** uma Conta Oficial certificada (necessária para mensagens de atendimento ao cliente); `APP_URL` em https na porta 443.

1. Na plataforma de desenvolvedores do WeChat, abra a sua Conta Oficial e copie o **AppID** e o **AppSecret**.
2. Se for exibida uma lista de IPs permitidos, adicione o IP do seu servidor (não verificado).
3. No app, abra **LINE, Zalo, Viber and more** > WeChat, preencha "AppID" e "AppSecret" e clique em Connect.
4. A tabela de contas mostra uma **Webhook URL** (`APP_URL/api/webhooks/messenger/wechat/{id}`) e um **Token**. Cole ambos no console (My Business > Official Account > Messaging and Event Pushing), com o modo de criptografia **plaintext** (o app não descriptografa os outros modos).

API: `POST /api/v1/channels/messenger/wechat` (`app_id`, `token` = AppSecret).

**Teste:** `integrations:check wechat`. Envie mensagem para a conta e responda em até 48 h (máximo de 5 respostas). Imagens, voz e vídeo apenas como anexos.

## Avito

Site: https://developers.avito.ru (não verificado); host da API `https://api.avito.ru`

**Pré-requisitos:** conta comercial no Avito com acesso à API; a Messenger API pode exigir assinatura paga (fonte de terceiros, confirme com o Avito); `APP_URL` em https.

1. Obtenha um **client ID** e um **client secret** nas configurações de API do Avito (localização: não verificado).
2. No app, abra **LINE, Zalo, Viber and more** > Avito, preencha "Avito client ID" e "Avito client secret" e clique em Connect. O webhook `APP_URL/api/webhooks/messenger/avito/{id}?s=...` é registrado automaticamente. API: `POST /api/v1/channels/messenger/avito` (`client_id`, `token` = client secret).

**Teste:** `integrations:check avito`. Escreva em um dos seus anúncios a partir de outra conta e responda no Chat.

## Allegro

Site: https://developer.allegro.pl/documentation

**Pré-requisitos:** conta de vendedor no Allegro; uma aplicação de API registrada; `APP_URL` em https; agendador em execução.

1. Registre uma aplicação (veja a documentação acima) com a URL de redirecionamento `APP_URL/messengers/oauth/allegro/callback`. Copie o **Client ID** e o **Client secret**.
2. A aplicação precisa do escopo `allegro:api:messaging`.
3. No app, abra **LINE, Zalo, Viber and more** > Allegro, preencha o client ID e o secret e depois clique em **Sign in with Allegro** (ou cole um "Refresh token" e clique em Connect).

Sem webhook: as mensagens são consultadas a cada 5 minutos (`php artisan messengers:poll`, ou "Synchronize now"). API: `POST /api/v1/channels/messenger/allegro` (`client_id`, `client_secret`, `token`).

**Teste:** `integrations:check allegro` (listado no grupo de pagamentos; mesmo host). Envie uma mensagem a partir de uma conta de comprador, sincronize e responda.

## Trendyol

Site: https://developers.trendyol.com/v2.0/docs/authorization

**Pré-requisitos:** conta de vendedor na Trendyol.

1. No painel do vendedor, nas informações de integração, copie **Seller ID**, **API Key** e **API Secret** (caminho do menu: não verificado).
2. No app, abra **LINE, Zalo, Viber and more** > Trendyol, preencha "Seller ID", "API key" e "API secret" e clique em Connect. API: `POST /api/v1/channels/messenger/trendyol` (`seller_id`, `token`, `api_secret`).

Sem webhook: as perguntas dos clientes são consultadas a cada 5 minutos.

**Teste:** `integrations:check trendyol`. Faça uma pergunta sobre um produto, sincronize e responda com 10 a 2000 caracteres (dentro do prazo do marketplace). Um teste de pergunta pode não ser possível sem um anúncio ativo.

## Apple Messages for Business (via Infobip)

Site: https://www.infobip.com/docs/apple-messages-for-business/get-started.md ; registro na Apple: https://register.apple.com/resources/messages/messaging-documentation/register-your-acct

**Pré-requisitos:** conta Apple Messages for Business aprovada pela Apple, com a Infobip como provedora de serviço de mensagens; conta na Infobip.

1. Registre a empresa na Apple e selecione a Infobip; anote o **business ID**.
2. Na Infobip, copie a **base URL** da sua conta (`https://<subdomain>.api.infobip.com`) e crie uma **API key**.
3. No app, abra **LINE, Zalo, Viber and more** > Apple Messages, preencha base URL, "API key" e "Apple business ID" e clique em Connect.
4. Copie a URL de webhook exibida (inclui o segredo `?s=`) e cadastre-a na Infobip como URL de mensagens recebidas (menu do portal: não verificado).

API: `POST /api/v1/channels/messenger/apple` (`base_url`, `token`, `sender`).

**Teste:** sem alvo em `integrations:check`. Inicie a conversa a partir de um dispositivo Apple (só o cliente pode fazer isso) e responda no Chat.

## RCS (via Infobip)

Site: https://infobip.com/docs/rcs/get-started

**Pré-requisitos:** conta Infobip com um remetente RCS aprovado (a disponibilidade depende da operadora).

1. Registre o remetente RCS na Infobip.
2. Copie a base URL da conta e uma API key.
3. No app, abra **LINE, Zalo, Viber and more** > RCS, preencha base URL, "API key" e "RCS sender" e clique em Connect.
4. Cole a URL exibida `APP_URL/api/webhooks/messenger/rcs/{id}?s=...` como URL de entrada do remetente na Infobip.

API: `POST /api/v1/channels/messenger/rcs` (`base_url`, `token`, `sender`).

**Teste:** sem alvo em `integrations:check`. Envie a partir de um telefone compatível com RCS e responda. Mídia recebida não é suportada.

## SMS (Twilio)

Site: https://www.twilio.com/docs/messaging/quickstart ; configuração do número: https://help.twilio.com/articles/223136047-Configuring-Phone-Numbers-to-Receive-and-Respond-to-SMS-and-MMS-Messages

**Pré-requisitos:** conta Twilio e um número com suporte a SMS (ou um Messaging Service); é necessário registrar o remetente no seu país (ex.: 10DLC nos EUA).

1. No Twilio Console, copie o **Account SID** e o **Auth Token**.
2. Compre ou escolha um número.
3. No app, abra **LINE, Zalo, Viber and more** > SMS (Twilio): SID, "Twilio Auth Token" e remetente (número `+` em E.164 ou SID do Messaging Service) e clique em Connect.
4. No número, defina "A message comes in" como a URL exibida (`APP_URL/api/webhooks/messenger/sms_twilio/{id}?s=...`), método POST. Com um Messaging Service, defina o webhook de entrada dele (não verificado).

API: `POST /api/v1/channels/messenger/sms_twilio` (`account_sid`, `token`, `from`).

**Teste:** `integrations:check twilio`. Envie um SMS para o número e responda. `APP_URL` deve coincidir exatamente com a URL configurada, senão a verificação de assinatura falha. Limites de conta de teste se aplicam.

## SMS (Telnyx)

Site: https://developers.telnyx.com/docs/messaging/messages/receive-message ; portal: https://portal.telnyx.com/#/app/messaging

**Pré-requisitos:** conta Telnyx e número com suporte a SMS.

1. Crie uma chave de API v2 no portal.
2. Crie um messaging profile e atribua o número a ele.
3. No app, abra **LINE, Zalo, Viber and more** > SMS (Telnyx): "Telnyx API key" e "Sender number (+15551234567)" e clique em Connect.
4. Defina a URL de webhook de entrada do profile como a `APP_URL/api/webhooks/messenger/sms_telnyx/{id}?s=...` exibida.

API: `POST /api/v1/channels/messenger/sms_telnyx` (`token`, `from`).

**Teste:** `integrations:check telnyx`. Envie um SMS para o número e responda.

## Website chat

Sem provedor externo. Site: o seu próprio.

1. No app, abra **Website chat**, informe o nome do site e clique em **Create chat widget**.
2. Defina título da janela, cor, mensagem de boas-vindas, "Sites allowed to show it" (recomendado) e "Ask name and e-mail".
3. Cole o snippet exibido (`<script src="APP_URL/w/{key}.js" async></script>`) antes de `</body>`.
4. Opcional: crie um agente de IA e atribua-o ao widget.

Sem chaves no `.env` e sem webhook externo (o navegador do visitante faz polling).

**Teste:** abra o site, envie uma mensagem e responda no Chat; a resposta aparece no widget. Sem alvo em `integrations:check`.

## E-mail (sua própria caixa de correio)

**Pré-requisitos:** uma caixa de correio com SMTP (e IMAP para receber). Gmail, Outlook e Yahoo exigem senha de aplicativo (o suporte do provedor a login com senha varia: não verificado).

1. No app, abra **Email** > Connect a mailbox.
2. Preencha "Email address" e "Sender name".
3. SMTP: servidor, porta (25, 465, 587 e 2525 são permitidas), segurança, usuário e senha.
4. IMAP (opcional): servidor, porta (143, 993) e segurança; usuário e senha em branco reutilizam os do SMTP.
5. **Test and connect**. As credenciais são armazenadas criptografadas no banco de dados. API: `POST /api/v1/channels/email`.

`.env` opcional: `EMAIL_FETCH_CRON`, `EMAIL_TIMEOUT`, `EMAIL_SMTP_PORTS`, `EMAIL_IMAP_PORTS`, `EMAIL_ALLOW_PRIVATE_HOSTS` (mantenha em false em hospedagens compartilhadas). As chaves `MAIL_*` são para e-mails do sistema (alertas, redefinição de senha), não para este canal.

**Teste:** envie para a caixa de correio a partir de outro endereço, aguarde o agendador (`php artisan email:fetch`) e responda no Chat. Sem alvo em `integrations:check`.

## Integrações de entrada relacionadas (não são canais de chat)

- **Ad leads (Meta e Google):** a tela **Ad leads** mostra as URLs de webhook (`APP_URL/api/webhooks/ads/meta/{key}`, `.../ads/google/{key}`), o verify token da Meta e a chave do Google. A Meta envia o campo `leadgen`. Passos do lado do provedor: não verificado.
- **Logs de chamadas de telefonia:** seu provedor envia as chamadas finalizadas para `APP_URL/api/webhooks/telephony/{userId}` com o cabeçalho `X-Telephony-Token` (ou `?token=`). Leia ou altere as configurações com `GET` e `PUT` em `/api/v1/telephony`. Isso registra chamadas; não envia mensagens.
