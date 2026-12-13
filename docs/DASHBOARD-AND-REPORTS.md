# Dashboard & reports

> All screenshots use **demo data** (`DEMO_MODE=true`, store "Loja Aurora", every date is relative to the day the demo is seeded). Nothing is real and nothing is sent to real customers.

Languages: **English** · [Português (Brasil)](DASHBOARD-E-RELATORIOS.pt-BR.md)

## 1. The new home dashboard

The first screen after login answers four questions: *what do I do first today?*, *is the CRM healthy?*, *how is the month going?*, *what is slipping away?*

![Dashboard](screenshots/dashboard.png)

| Block | What it shows |
|---|---|
| **Mission control alerts** | Disconnected channels, customers who asked for a person, conversations over the SLA. |
| **Briefing** ("Your day in a few lines") | A short list of what needs action: leads waiting more than a day, overdue tasks, deals stalled, today's agenda, month goal status. Every line links to a page **every role can open**. |
| **CRM health** | Score 0–100 with a per-component breakdown (below). |
| **KPIs** | Closed revenue, deals won, new contacts, messages received — last 14 days vs the previous 14, with sparkline. |
| **This month** | Won so far, projection to month end, comparison with the *same stretch* of last month, progress to the team goal. |
| **Open funnel** | Open deals and value per stage. |
| **Cooling deals** | Deals with no movement for N days (per-account *Stale deals* setting, default 14). |
| **Cold leads** | Chats where the customer wrote last and nobody answered. |
| **Agenda** | Today's tasks and bookings. |
| **Recent wins** | Last 7 days. |
| **Sending** | Sending health + best send window summary. |

![Briefing and health](screenshots/dashboard-briefing.png)

![KPIs](screenshots/dashboard-kpis.png)

![Month and goal](screenshots/dashboard-month.png)

![Agenda](screenshots/dashboard-agenda.png)

### CRM health score

| Component | Weight |
|---|---|
| Replying on time | 30 |
| Leads without waiting | 25 |
| Channels online | 15 |
| Tasks on schedule | 15 |
| Deals moving | 15 |
| Sending health | 10 |

Status: **great** ≥ 85 · **good** ≥ 65 · **needs attention** ≥ 40 · **critical** below 40. Components that do not apply (e.g. a role without deals) are left out and the rest is re-weighted.

### Month goal

The goal is the team goal (*Goals*, member 0, metric *won value*). *On track* compares what is won so far plus the projection with the goal. "vs last month" compares with the **same days** of last month, never with the full previous month.

### Roles

Each person sees only what their role allows: an attendant sees conversations, tasks and deals they may access; money blocks need the deals/reports permissions. Links in the briefing only point to pages available to every role.

![Attendant view](screenshots/dashboard-attendant.png)

![Portuguese UI](screenshots/dashboard-briefing-pt.png)

### API & MCP

| Access | Name |
|---|---|
| REST | `GET /api/v1/dashboard/overview` |
| MCP tool | `get_dashboard_overview` (open to every role; the content is filtered by role) |

## 2. The ten new reports

All reports are on **Reports**, in the REST API and as MCP tools, and respect the role permissions (`reports`). The text under each chart tells the verdict in plain words (e.g. "improving", "down").

| Report | What it answers | REST (`/api/v1/…`) | MCP tool |
|---|---|---|---|
| Campaign performance | Which campaigns got delivered / answered / failed | `analytics/campaigns` | `get_campaign_performance` |
| Sending health | Failures, no-WhatsApp, opt-outs, revoked per week | `analytics/send-health` | `get_send_health` |
| Best send window | Answer rate by hour and weekday | `analytics/send-window` | `get_best_send_window` |
| Contact base health | Growth vs opt-outs | `analytics/contact-base` | `get_contact_base_health` |
| Cold leads | Customer wrote last, nobody answered | `analytics/cold-leads` | `list_cold_leads` |
| Lost reasons | Why deals are lost (count, value, share) | `analytics/lost-reasons` | `get_lost_reasons` |
| Sales cycle | Days from creation to won | `analytics/sales-cycle` | `get_sales_cycle` |
| Seller ranking | Won value and deals per seller | `analytics/sellers` | `get_seller_ranking` |
| AI resolution | How many chats the AI closed without a person | `analytics/ai-resolution` | `get_ai_resolution` |
| Platform revenue *(admin only)* | Subscription revenue, invoices, new/cancelled | `admin/revenue` | `admin_get_revenue_report` |

![Campaign performance](screenshots/report-campaigns.png)
![Sending health](screenshots/report-health.png)
![Best send window](screenshots/report-window.png)
![Contact base health](screenshots/report-base.png)
![Cold leads](screenshots/report-cold.png)
![Lost reasons](screenshots/report-lost.png)
![Sales cycle](screenshots/report-cycle.png)
![Seller ranking](screenshots/report-sellers.png)
![AI resolution](screenshots/report-ai.png)
![Platform revenue](screenshots/report-revenue.png)

## 3. More reports, comparison, export and meetings

Eight more reports (all under *Reports*, `GET /api/v1/analytics/...`, MCP tools of the same name):

| Report | Question it answers |
|---|---|
| Message effectiveness | Which messages and templates get replies |
| Top products | What sells, with value and share |
| Stage bottlenecks | Where deals stay longer than usual |
| Source ROI | Return per lead source, with the costs you inform (`source-costs`) |
| Conversation topics | What customers talk about, and what is rising |
| Stage forecast | Expected revenue by pipeline stage |
| Repurchase | Who is due to buy again |
| Service quality | First-reply time, answered rate, CSAT per attendant |

![Message effectiveness](screenshots/report-messages.png)
![Top products](screenshots/report-products.png)
![Stage bottlenecks](screenshots/report-bottlenecks.png)
![Source ROI](screenshots/report-source-roi.png)
![Topics](screenshots/report-topics.png)
![Stage forecast](screenshots/report-stage-forecast.png)
![Repurchase](screenshots/report-repurchase.png)
![Service quality](screenshots/report-quality.png)

- **Compare periods:** `?compare=previous|year` shows the change against the previous period or the same dates a year ago (`compare_report`).
- **Export:** CSV or PDF of any report (`export_report`).
- **Scheduled reports:** e-mailed daily/weekly/monthly (`list/create/delete_report_schedule`; hourly command `reports:send-scheduled`).
- **Weekly meeting** (`/weekly-review`, `get_weekly_review`): talking points, numbers vs previous week, highlights, printable.
- **Customize the dashboard:** reorder and hide sections per person (`get/set_dashboard_layout`).
- **Daily summary and alerts:** the briefing by e-mail/WhatsApp each morning; alerts in the bell (`get/update_summary_settings`, `send_daily_summary_now`).
- **My month:** the person's own goal and ranking. **Cold-lead drafts:** AI drafts a follow-up per cold lead (`draft_cold_lead_replies`).

![Weekly meeting](screenshots/weekly-review.png)
![Customize dashboard](screenshots/dashboard-customize.png)

## 4. Run the demo and regenerate the screenshots

```bash
export DEMO_MODE=true
php artisan migrate --force
php artisan demo:seed --fresh       # dates are relative to today
php artisan serve --port=8099
# logins (password demo1234): demo@sama.demo (owner), fernanda@sama.demo / lucas@sama.demo (attendants), paulo@sama.demo (analyst)

# screenshots (needs Playwright + chart.js and bootstrap-icons from npm, see the header of the script)
NODE_PATH=$(npm root -g) node scripts/demo-screenshots.js
```

The images are written to `docs/screenshots/`.
