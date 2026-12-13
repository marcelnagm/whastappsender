# Painel e relatórios

> Todos os screenshots usam **dados de demonstração** (`DEMO_MODE=true`, loja "Loja Aurora", datas sempre relativas ao dia em que o demo é gerado). Nada é real e nada é enviado a clientes.

Idiomas: [English](DASHBOARD-AND-REPORTS.md) · **Português (Brasil)**

## 1. O novo painel inicial

A primeira tela responde: *o que faço primeiro hoje?*, *o CRM está saudável?*, *como está o mês?*, *o que está escapando?*

![Painel](screenshots/dashboard-briefing-pt.png)

| Bloco | O que mostra |
|---|---|
| **Alertas da central** | Canais desconectados, clientes que pediram uma pessoa, conversas acima do SLA. |
| **Resumo do dia** | Lista curta do que pede ação: leads esperando há mais de um dia, tarefas atrasadas, negócios parados, agenda de hoje, situação da meta. Cada linha leva a uma página que **qualquer perfil** pode abrir. |
| **Saúde do CRM** | Nota de 0 a 100 com detalhamento por componente. |
| **Indicadores** | Receita fechada, negócios ganhos, novos contatos e mensagens recebidas — 14 dias vs 14 anteriores, com minigráfico. |
| **Este mês** | Ganho até agora, projeção até o fim do mês, comparação com o **mesmo trecho** do mês passado e progresso da meta da equipe. |
| **Funil em aberto** | Negócios e valor por etapa. |
| **Negócios esfriando** | Sem movimento há N dias (configuração *Negócios parados*, padrão 14). |
| **Leads frios** | Conversas em que o cliente escreveu por último e ninguém respondeu. |
| **Agenda** | Tarefas e agendamentos de hoje. |
| **Vitórias recentes** | Últimos 7 dias. |
| **Envios** | Saúde dos envios + melhor janela. |

![Indicadores](screenshots/dashboard-kpis.png)
![Mês e meta](screenshots/dashboard-month.png)
![Agenda](screenshots/dashboard-agenda.png)
![Visão do atendente](screenshots/dashboard-attendant.png)

### Nota de saúde do CRM

| Componente | Peso |
|---|---|
| Respondendo no prazo | 30 |
| Leads sem espera | 25 |
| Canais online | 15 |
| Tarefas em dia | 15 |
| Negócios em andamento | 15 |
| Saúde dos envios | 10 |

Situação: **ótima** ≥ 85 · **boa** ≥ 65 · **precisa de atenção** ≥ 40 · **crítica** abaixo disso. Componentes que não se aplicam ao perfil ficam de fora e o restante é reponderado.

### Meta do mês

Usa a meta da equipe (*Metas*, membro 0, métrica valor ganho). "vs mês passado" compara com os **mesmos dias** do mês anterior, nunca com o mês inteiro.

### API e MCP

| Acesso | Nome |
|---|---|
| REST | `GET /api/v1/dashboard/overview` |
| Ferramenta MCP | `get_dashboard_overview` (aberta a todos os perfis; o conteúdo é filtrado) |

## 2. Os dez novos relatórios

Estão em **Relatórios**, na API REST e como ferramentas MCP, respeitando as permissões. O texto sob cada gráfico dá o veredito em linguagem simples.

| Relatório | Responde | REST (`/api/v1/…`) | Ferramenta MCP |
|---|---|---|---|
| Desempenho das campanhas | Entregues / respondidas / falhas | `analytics/campaigns` | `get_campaign_performance` |
| Saúde dos envios | Falhas, sem WhatsApp, opt-outs, revogados por semana | `analytics/send-health` | `get_send_health` |
| Melhor janela de envio | Taxa de resposta por hora e dia | `analytics/send-window` | `get_best_send_window` |
| Saúde da base | Crescimento vs saídas | `analytics/contact-base` | `get_contact_base_health` |
| Leads frios | Cliente escreveu por último | `analytics/cold-leads` | `list_cold_leads` |
| Motivos de perda | Por que perdemos negócios | `analytics/lost-reasons` | `get_lost_reasons` |
| Ciclo de vendas | Dias da criação ao ganho | `analytics/sales-cycle` | `get_sales_cycle` |
| Ranking de vendedores | Valor e negócios ganhos | `analytics/sellers` | `get_seller_ranking` |
| Resolução pela IA | Conversas encerradas pela IA sem pessoa | `analytics/ai-resolution` | `get_ai_resolution` |
| Receita da plataforma *(só admin)* | Assinaturas, faturas, novas/canceladas | `admin/revenue` | `admin_get_revenue_report` |

![Campanhas](screenshots/report-campaigns.png)
![Saúde dos envios](screenshots/report-health.png)
![Janela de envio](screenshots/report-window.png)
![Saúde da base](screenshots/report-base.png)
![Leads frios](screenshots/report-cold.png)
![Motivos de perda](screenshots/report-lost.png)
![Ciclo de vendas](screenshots/report-cycle.png)
![Vendedores](screenshots/report-sellers.png)
![Resolução pela IA](screenshots/report-ai.png)
![Receita da plataforma](screenshots/report-revenue.png)

## 3. Mais relatórios, comparação, exportação e reunião

Oito relatórios novos (em *Relatórios*, `GET /api/v1/analytics/...`, ferramentas MCP de mesmo nome): efetividade das mensagens, produtos mais vendidos, gargalos por etapa, retorno por origem (com custos informados), assuntos das conversas, previsão por etapa, recompra e qualidade do atendimento.

![Efetividade das mensagens](screenshots/report-messages.png)
![Produtos](screenshots/report-products.png)
![Gargalos](screenshots/report-bottlenecks.png)
![Retorno por origem](screenshots/report-source-roi.png)
![Assuntos](screenshots/report-topics.png)
![Previsão por etapa](screenshots/report-stage-forecast.png)
![Recompra](screenshots/report-repurchase.png)
![Qualidade do atendimento](screenshots/report-quality.png)

- **Comparar períodos:** `?compare=previous|year`. **Exportar:** CSV ou PDF. **Agendar:** envio por e-mail (diário, semanal, mensal).
- **Reunião semanal** (`/weekly-review`): pontos de pauta, números contra a semana anterior e destaques, pronta para imprimir.
- **Personalizar o dashboard:** reordenar e ocultar blocos por pessoa. **Resumo diário e alertas:** briefing por e-mail/WhatsApp e avisos no sino. **Meu mês:** meta e posição do vendedor. **Rascunhos para leads frios:** a IA sugere a mensagem de retomada.

![Reunião semanal](screenshots/weekly-review.png)
![Personalizar dashboard](screenshots/dashboard-customize.png)

## 4. Rodar o demo e refazer os screenshots

```bash
export DEMO_MODE=true
php artisan migrate --force
php artisan demo:seed --fresh
php artisan serve --port=8099
# logins (senha demo1234): demo@sama.demo (dono), fernanda@sama.demo / lucas@sama.demo (atendentes), paulo@sama.demo (analista)
NODE_PATH=$(npm root -g) node scripts/demo-screenshots.js
```
