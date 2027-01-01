# Guia de configuração de integrações

Cobre serviços externos, exceto Stripe e outros gateways de cobrança/pagamento (documentados em outro lugar) e canais de chat, a menos que sejam necessários aqui.

"Não verificado" significa que o detalhe não foi confirmado neste repositório nem em uma fonte oficial. Os menus dos consoles dos fornecedores mudam; siga a documentação do fornecedor se forem diferentes.

## Geral

- Defina `APP_URL` com o endereço https público; as URLs de callback e de webhook são montadas a partir dele.
- Após editar o `.env`, execute `php artisan config:clear` (ou recrie com `config:cache`).
- Recursos agendados precisam de cron executando `php artisan schedule:run` a cada minuto; jobs em fila precisam de um worker de fila.
- As verificações são somente leitura: `php artisan integrations:check [name|group]` (grupos `ai`, `channels`, `payments`, `services`). `ok` = chave aceita; `reachable` = o host respondeu, nenhuma chave testada; `auth_failed`, `error`, `unreachable` fazem o comando falhar.

## Provedores de IA

Passos comuns:

1. Crie uma conta no provedor e uma chave de API na URL abaixo (as regras de cobrança ou cota são do provedor).
2. Defina a chave no `.env` (compartilhada por usuários que deixam a própria chave vazia) ou faça com que cada usuário insira a chave em **AI agents** > agente > **API key**.
3. No agente, escolha **Provider** e **Model** (qualquer id de modelo pode ser digitado).
4. Teste: **Test connection** no formulário do agente. Para chaves do `.env`: `php artisan integrations:check ai` (ou um id de provedor, por exemplo `groq`).

| Provedor (id) | Console de chaves | Chave no `.env` |
|---|---|---|
| Groq (`groq`) | https://console.groq.com/keys | `GROQ_API_KEY` |
| OpenAI (`openai`) | https://platform.openai.com/api-keys | `OPENAI_API_KEY` |
| Anthropic (`anthropic`) | https://console.anthropic.com/settings/keys | `ANTHROPIC_API_KEY` |
| Google Gemini (`gemini`) | https://aistudio.google.com/apikey | `GEMINI_API_KEY` |
| DeepSeek (`deepseek`) | https://platform.deepseek.com/api_keys | `DEEPSEEK_API_KEY` |
| Mistral (`mistral`) | https://console.mistral.ai/api-keys | `MISTRAL_API_KEY` |
| OpenRouter (`openrouter`) | https://openrouter.ai/keys | `OPENROUTER_API_KEY` |

Opcionais: `AI_TIMEOUT`, `AI_BUSINESS_TZ`, `AI_BUSINESS_START`, `AI_BUSINESS_END`, `AI_INSIGHT_MODEL_GROQ`, `AI_INSIGHT_MODEL_OPENAI`, `AI_INSIGHT_MODEL_ANTHROPIC`.

Modelos de mídia (substitua somente se necessário):

- Groq: `AI_TRANSCRIPTION_MODEL_GROQ`, `AI_VISION_MODEL_GROQ`, `AI_SPEECH_MODEL_GROQ`, `AI_SPEECH_VOICE_GROQ`.
- OpenAI: `AI_TRANSCRIPTION_MODEL_OPENAI`, `AI_VISION_MODEL_OPENAI`.

### Respostas de voz da OpenAI

Desativado por padrão; não verificado com uma chave real.

1. Configure uma chave da OpenAI como descrito acima.
2. Defina `AI_SPEECH_OPENAI_ENABLED=true`.
3. Opcional: `AI_SPEECH_MODEL_OPENAI`, `AI_SPEECH_VOICE_OPENAI`.
4. Teste com uma resposta de voz em um número de teste. O `integrations:check` testa apenas a chave, não a fala.

### Ollama (local / auto-hospedado)

Modelos: https://ollama.com/library. Sem chave.

1. Instale o Ollama e baixe um modelo em um host que o servidor da aplicação consiga acessar.
2. No agente, escolha Ollama e defina **Endpoint URL** (padrão `http://localhost:11434/v1`; no Docker, `localhost` é o próprio container da aplicação).
3. Para localhost ou endereços privados, defina `AI_ALLOW_PRIVATE_HOSTS=true` (padrão apenas quando `APP_ENV=local`). Mantenha como false em hospedagem compartilhada.
4. Teste: **Test connection**. O `integrations:check ollama` testa apenas a URL padrão.

### Personalizado (compatível com OpenAI)

1. Obtenha a base URL e a chave (se houver) com o seu serviço.
2. No agente, escolha Custom e defina **Endpoint URL**, **Model** e **API key**. Hosts privados exigem `AI_ALLOW_PRIVATE_HOSTS=true`.
3. Teste: **Test connection** (não coberto pelo `integrations:check`).

## Embeddings e Qdrant

### Embeddings (base de conhecimento do negócio)

Somente OpenAI e Mistral são usados para embeddings hospedados; sem chave, é usado um comparador de palavras integrado.

1. Ordem de preferência: uma chave salva em um dos agentes OpenAI/Mistral da conta, depois `OPENAI_API_KEY`, depois `MISTRAL_API_KEY`.
2. Opcional: `RAG_OPENAI_EMBEDDING_MODEL`, `RAG_MISTRAL_EMBEDDING_MODEL`.
3. Abra **Business knowledge**, adicione conteúdo e use **Re-index all** após trocar o embedder.
4. Teste: faça uma pergunta de exemplo no campo de busca dessa página.

### Qdrant (armazenamento vetorial opcional)

Documentação: https://qdrant.tech/documentation/cloud/cluster-access/. O armazenamento padrão é o banco de dados da aplicação.

1. Stack Docker de produção (`.docker/docker-compose.yml`): `docker compose --profile qdrant up -d`. Ou crie um cluster gerenciado e copie a URL e a chave de API dele.
2. Defina `RAG_VECTOR_STORE=qdrant`, `QDRANT_URL`, `QDRANT_API_KEY` (se o servidor exigir). Opcional: `QDRANT_COLLECTION` (padrão `sama_knowledge`).
3. Reindexe o conhecimento.
4. Teste: `php artisan integrations:check qdrant`. Ele está no grupo `services`, portanto `integrations:check ai` não o inclui. Sem chave de API, o resultado é `reachable`.

## Calendários

As conexões são feitas em **Sales operations** > calendar. A sincronização roda a cada 15 minutos (`calendar:sync`) e tem **Sync now**. O código foi testado apenas com simulações (fakes): teste primeiro com a sua própria aplicação. Um link iCal somente leitura na mesma tela não precisa de configuração.

### Google Calendar e Meet

Documentação: https://developers.google.com/workspace/calendar/api/quickstart/js

Pré-requisitos: uma conta Google e um projeto no Google Cloud.

1. No Google Cloud Console, crie ou selecione um projeto e ative a Google Calendar API.
2. Configure a tela de consentimento OAuth com os escopos `openid`, `email`, `https://www.googleapis.com/auth/calendar.events`. Enquanto não estiver publicada, adicione usuários de teste. O Google pode exigir verificação do app para uso público (não verificado).
3. Crie um OAuth client ID do tipo Web application.
4. URI de redirecionamento autorizado: `APP_URL/sales-ops/calendar/callback/google`
5. Defina `GOOGLE_CALENDAR_CLIENT_ID` e `GOOGLE_CALENDAR_CLIENT_SECRET`.
6. Clique em **Connect**; ative **Meeting link on bookings** para os links do Meet.
7. Teste: **Sync now**, depois verifique se há uma tarefa com data de vencimento no Google Calendar. O `integrations:check google_calendar` testa apenas a acessibilidade.

### Microsoft Outlook e Teams

Documentação: https://learn.microsoft.com/en-us/graph/auth-register-app-v2?view=graph-r

Pré-requisitos: um tenant do Microsoft Entra com permissão para registrar aplicativos. Os links do Teams usam `teamsForBusiness`, então é esperada uma conta corporativa ou escolar com Teams.

1. No Microsoft Entra admin center, registre um aplicativo. Escolha os tipos de conta compatíveis que correspondam à configuração do tenant abaixo.
2. Adicione um Web redirect URI: `APP_URL/sales-ops/calendar/callback/microsoft`
3. Crie um client secret e copie o valor (não o ID). Anote a data de expiração.
4. Adicione as permissões delegadas do Microsoft Graph `offline_access`, `User.Read`, `Calendars.ReadWrite`; conceda consentimento de administrador se o seu tenant exigir.
5. Defina `MICROSOFT_CALENDAR_CLIENT_ID` (application ID), `MICROSOFT_CALENDAR_CLIENT_SECRET`, `MICROSOFT_CALENDAR_TENANT` (`common` por padrão, ou o ID do seu tenant).
6. Clique em **Connect**; ative **Meeting link on bookings** para os links do Teams.
7. Teste: **Sync now**. O `integrations:check microsoft_graph` testa apenas a acessibilidade.

## ERP

### SAP Business One (Service Layer)

URL da documentação do fornecedor: não verificado. Testado apenas com simulações (fakes): valide primeiro em uma empresa de teste.

Pré-requisitos: Service Layer acessível pela rede a partir do servidor da aplicação, um certificado TLS válido e um usuário SAP autorizado a ler itens e parceiros de negócio e a criar pedidos de venda.

1. Peça ao administrador do SAP o endereço do Service Layer (o exemplo do formulário é `https://sap-host:50000`), o nome do banco de dados da empresa, o usuário e a senha.
2. Em **Sales operations** > ERP, preencha a base URL (sem `/b1s/v1`), CompanyDB, usuário e senha, depois conecte. Um login é tentado imediatamente.
3. Use **Sync now** (também de hora em hora, `erp:sync`). Os itens viram produtos (lista de preços 1); clientes com telefone viram contatos.
4. Negócios ganhos viram pedidos se o envio de pedidos estiver ativado; o contato precisa de um código de cliente no ERP e o negócio precisa de itens com SKUs sincronizados.
5. Teste: sincronize, confira as contagens e qualquer erro exibido, depois envie um negócio de teste. Não há chaves no `.env`.

### Outros ERPs

Não existe outro conector nativo (o tipo de conexão é `sap_b1`). Use **Outbound webhooks** (por exemplo `order.created`, `deal.won`) e a API REST, diretamente ou por meio de uma ferramenta de automação.

## Telefonia

Qualquer provedor que consiga chamar uma URL quando a ligação termina (os campos no estilo Twilio são aceitos). Documentação do Twilio: https://www.twilio.com/docs/usage/webhooks/voice-webhooks. Para outros provedores, como a Zenvia: configuração não verificada.

1. Em **Sales operations** > calls, ative a telefonia e copie a **Webhook URL** (`APP_URL/api/webhooks/telephony/{user}` com um token secreto).
2. No provedor, defina-a como o callback de status da ligação / fim de ligação (POST, formulário ou JSON). O token vai em `?token=` ou no cabeçalho `X-Telephony-Token`. No Twilio, a localização exata no console não foi verificada.
3. Campos lidos: `id`/`CallSid`/`call_id`, `direction`, `from`, `to`, `status`/`CallStatus`, `duration`/`CallDuration` (em segundos), `started_at`, `recording_url` (https), `agent_email`.
4. Defina **Call link** para discagem com um clique, contendo `{phone}` e começando com `tel:`, `sip:`, `sips:`, `callto:` ou `https://`.
5. Teste: finalize uma ligação ou envie um exemplo por POST ao webhook; espere `{"ok":true,"logged":true}` e a ligação na lista. Não há chaves no `.env`.

## Plataformas de anúncios

Tela: **Ad leads** (menu). Ela mostra as URLs de webhook por conta, o verify token e a chave do Google. Não há chaves no `.env` para credenciais.

### Meta lead ads

Documentação: https://developers.facebook.com/docs/marketing-api/guides/lead-ads/retrieving

Pré-requisitos: um app da Meta, uma Página do Facebook com formulário de leads, acesso de administrador à Página. Revisão do app / permissões como `leads_retrieval`: consulte a documentação da Meta (não verificado aqui).

1. Copie a **Webhook URL** da Meta (`APP_URL/api/webhooks/ads/meta/{key}`) e o **Verify token**.
2. No painel do app da Meta, adicione Webhooks para o objeto Page, cole ambos e assine `leadgen`; também assine a Página no app.
3. Cole o App secret (configurações do app) e um Page access token nos campos secretos da tela. Campos vazios mantêm os valores salvos.
4. Marque a opção de consentimento somente se os seus formulários pedirem consentimento para marketing; salve.
5. Teste: envie um lead de teste com a ferramenta de testes de lead da Meta e confira a lista. Uma resposta 503 significa que o lead não pôde ser lido e que a Meta deve tentar novamente.

O endereço da Graph API e a versão vêm de `FACEBOOK_GRAPH_URL` / `FACEBOOK_API_VERSION` (os padrões normalmente bastam).

### Meta Conversions API

Documentação: https://developers.facebook.com/documentation/ads-commerce/conversions-api/get-started

1. No Meta Events Manager, obtenha o ID do Pixel (dataset) e gere um access token da Conversions API.
2. Informe o ID do Pixel e o token da CAPI na tela e marque **Report won deals to Meta**.
3. Leads ganhos da Meta são enviados como `Purchase` a cada 10 minutos (`ads:conversions`), em até 3 tentativas, somente se fechados em até 7 dias.
4. Teste: ganhe um negócio de um lead da Meta que não seja de teste, depois verifique a coluna **Conversion** e o Events Manager. Isso envia um evento real.

### Webhook de formulário de leads do Google Ads

Documentação: https://support.google.com/google-ads/answer/16729613 e https://developers.google.com/google-ads/webhook/docs/faq

1. Copie a **Webhook URL** do Google (`APP_URL/api/webhooks/ads/google/{key}`) e a **Key**.
2. No Google Ads, edite o asset do formulário de leads > entrega por webhook, e cole ambos.
3. Teste: use o botão de envio de dados de teste do Google. Leads de teste aparecem como "(test)" e não criam contatos.

### CSV de conversões do Google Ads

1. Em **Ad leads**, use **Download Google conversions (CSV)**: leads ganhos, não de teste, com um click ID, fechados nos últimos 90 dias.
2. No Google Ads, crie uma ação de conversão de importação a partir de cliques com nome igual ao nome da conversão do CSV (padrão `CRM sale`), depois faça o upload em uploads de conversões.
3. Teste: confira os resultados do upload no Google Ads. Os click IDs exigem auto-tagging (não verificado).

## Publicação em redes sociais (Página do Facebook e Instagram)

Usa as contas conectadas em **Facebook** e **Instagram**. Documentação: https://developers.facebook.com

1. No seu app da Meta, configure o Messenger (Facebook) e/ou a configuração da API do Instagram. O Instagram exige uma conta Business ou Creator.
2. Defina `INSTAGRAM_APP_SECRET` e `INSTAGRAM_VERIFY_TOKEN` (uma string aleatória sua); `FACEBOOK_APP_SECRET` e `FACEBOOK_VERIFY_TOKEN` usam esses valores por padrão.
3. URLs de callback de webhook: `APP_URL/api/webhooks/facebook` e `APP_URL/api/webhooks/instagram`.
4. Gere o access token da Página / do Instagram no painel e cole na tela correspondente.
5. A publicação exige permissões de publicação de conteúdo além das de mensagens; nomes exatos e requisitos de revisão: não verificado.
6. Teste: em **Social posts**, agende uma publicação (isso publica de forma pública; o Instagram exige uma URL https de imagem). O `social:publish` roda a cada minuto. Os erros aparecem na publicação.

## BrasilAPI

https://brasilapi.com.br. Pública, sem chave, sem configuração no `.env`. Usada para preencher dados da empresa a partir de um CNPJ.

1. Em **Companies**, informe um CNPJ de 14 dígitos e execute o enriquecimento.
2. Teste: `php artisan integrations:check brasilapi` (espera `reachable`).

## E-mail

### E-mail de sistema de saída (SMTP)

Para alertas, faturas e redefinição de senha.

1. Obtenha o host, a porta, o usuário e a senha SMTP com o seu provedor de e-mail (use uma senha de aplicativo quando exigido).
2. Defina `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`.
3. Publique os registros SPF, DKIM e DMARC conforme orientado pelo provedor.
4. Teste: solicite a redefinição de senha de uma conta de teste e confira a caixa de entrada e os logs.

### Canal de caixa de e-mail (SMTP + IMAP de entrada)

O e-mail de entrada é consultado via IMAP; não há webhook de e-mail de entrada.

1. Abra **Email** > **Connect a mailbox**. Gmail, Outlook e Yahoo exigem senha de aplicativo. Alguns provedores exigem OAuth e podem rejeitar login com senha (não verificado).
2. Preencha o endereço, o nome do remetente e o servidor SMTP, porta, segurança, usuário e senha.
3. Para recebimento, preencha o servidor IMAP, porta e segurança; usuário e senha são, por padrão, os do SMTP. Deixe o servidor vazio para apenas envio.
4. Clique em **Test and connect**. Somente e-mails que chegarem depois são importados (`email:fetch`, a cada minuto por padrão).
5. `.env` opcional: `EMAIL_FETCH_CRON`, `EMAIL_MAX_PER_POLL`, `EMAIL_TIMEOUT`, `EMAIL_SMTP_PORTS`, `EMAIL_IMAP_PORTS`, `EMAIL_ALLOW_PRIVATE_HOSTS`, `EMAIL_AI_MAX_REPLIES_PER_DAY`.
6. Teste: envie um e-mail para a caixa a partir de outro endereço e confira o chat.

## Web Push

Sem conta de terceiros. Exige https.

1. Execute `php artisan webpush:keys`.
2. Copie a linha `WEBPUSH_VAPID_PRIVATE` impressa para o `.env` (segredo; trocá-la desconecta os dispositivos inscritos).
3. Opcional: `WEBPUSH_SUBJECT` (um endereço `mailto:`; o padrão é `MAIL_FROM_ADDRESS`).
4. Cada usuário abre **Mobile app** > **Turn on notifications** (no iPhone, adicione antes o app à tela de início).
5. Teste: **Send a test**.

## Typebot

https://typebot.io (na nuvem ou auto-hospedado). Veja também "Typebot flows" no README.

1. Auto-hospedado, stack de produção: defina `TYPEBOT_DB_PASSWORD`, `TYPEBOT_ENCRYPTION_SECRET` (32 caracteres), `TYPEBOT_BUILDER_URL`, `TYPEBOT_VIEWER_URL`, `TYPEBOT_ADMIN_EMAIL`; abra as portas 8443/8444; `docker compose up -d`. Local: `./start-local.sh --typebot`.
2. Crie e publique um bot; copie o seu ID público (Share > última parte do link).
3. Na tela **Typebot**, informe o endereço do viewer e o ID público, e salve.
4. Para transferência para humano, adicione um bloco de requisição HTTP: `POST {{handoff_url}}`.
5. Teste: **Test the connection**.

## Webhooks de saída (Zapier, n8n, Make, sistema próprio)

1. Na ferramenta receptora, crie um gatilho "catch webhook" e copie a URL (somente https público).
2. Em **Outbound webhooks**, adicione a URL e escolha os eventos (até 10 endpoints).
3. Verifique `X-Sama-Signature`: `sha256=` + HMAC-SHA256 do corpo bruto usando o segredo do endpoint.
4. Teste: **Send test**, depois confira **Latest deliveries** (**Send again** para tentar novamente). Precisa de um worker de fila.
