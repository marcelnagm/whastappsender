<?php

namespace App\Demo;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Made-up data for the presentation mode: a small gift and coffee shop ("Loja Aurora") with a team of every role, five channels, contacts,
 * conversations, a sales pipeline, campaigns and every copilot feature. Rows are written straight to the tables (no model events, no jobs,
 * no HTTP), relative to "now" so the data always looks current. Columns that do not exist in a given installation are skipped.
 */
class DemoData
{
    private array $cols = [];
    public array $ids = [];

    public function run(): array
    {
        $now = now();
        $this->team();
        $this->commerce();
        $this->channels();
        $this->contacts();
        $this->conversations();
        $this->pipeline();
        $this->work();
        $this->campaigns();
        $this->copilot();
        $this->platform();

        return ['owner' => 'demo@sama.demo', 'password' => config('demo.password'), 'members' => $this->ids['members'], 'contacts' => count($this->ids['contacts']), 'chats' => count($this->ids['chats']), 'deals' => count($this->ids['deals'])];
    }

    // ---- helpers ----------------------------------------------------------------------------------------------------------

    private function ins(string $table, array $row): int
    {
        $this->cols[$table] ??= array_flip(Schema::getColumnListing($table));
        $now = now();
        foreach (['created_at', 'updated_at'] as $c) {
            if (isset($this->cols[$table][$c]) && !array_key_exists($c, $row)) {
                $row[$c] = $now;
            }
        }
        $row = array_intersect_key($row, $this->cols[$table]);
        foreach ($row as $k => $v) {
            if (is_array($v)) {
                $row[$k] = json_encode($v, JSON_UNESCAPED_UNICODE);
            }
        }
        if (isset($this->cols[$table]['id']) || !array_key_exists('id', $this->cols[$table])) {
            return (int) DB::table($table)->insertGetId($row);
        }
        DB::table($table)->insert($row);

        return 0;
    }

    private function ago(int $minutes): Carbon
    {
        return now()->subMinutes($minutes);
    }

    private function uid(): int
    {
        return $this->ids['owner'];
    }

    // ---- team -------------------------------------------------------------------------------------------------------------

    private function team(): void
    {
        $pw = Hash::make((string) config('demo.password'));
        $owner = $this->ins('users', ['name' => 'Marina Duarte', 'email' => 'demo@sama.demo', 'username' => 'marina', 'password' => $pw, 'role' => 'admin', 'active' => 1, 'locale' => 'pt_BR',
            'chat_signature' => 'Marina', 'chat_assign_mode' => 'balanced', 'consent_required' => 0, 'ai_enabled' => 1, 'ai_mode' => 'assist', 'billing_currency' => 'BRL', 'email_verified_at' => now()]);
        $this->ids['owner'] = $owner;
        $members = [['Rafael Lima', 'rafael', 'admin'], ['Beatriz Souza', 'beatriz', 'approver'], ['Camila Ramos', 'camila', 'creator'], ['Diego Alves', 'diego', 'sender'],
            ['Fernanda Costa', 'fernanda', 'agent'], ['Lucas Prado', 'lucas', 'agent'], ['Paulo Mendes', 'paulo', 'analyst']];
        foreach ($members as [$name, $user, $role]) {
            $id = $this->ins('users', ['name' => $name, 'email' => $user . '@sama.demo', 'username' => $user, 'password' => $pw, 'role' => 'user', 'parent_user_id' => $owner, 'team_role' => $role,
                'active' => 1, 'locale' => 'pt_BR', 'chat_signature' => explode(' ', $name)[0], 'email_verified_at' => now()]);
            $this->ids['member'][$role][] = $id;
            $this->ids['members'][] = ['email' => $user . '@sama.demo', 'role' => $role, 'name' => $name];
            $this->ids['team'][$user] = $id;
        }
        $this->ids['team']['marina'] = $owner;
        $plan = (int) DB::table('plans')->where('slug', 'business')->value('id');
        $sub = $this->ins('subscriptions', ['user_id' => $owner, 'plan_id' => $plan, 'status' => 'active', 'cycle' => 'monthly', 'started_at' => now()->subMonths(5), 'current_period_start' => now()->subDays(12),
            'current_period_end' => now()->addDays(18), 'gateway' => 'demo', 'auto_renew' => 1, 'payment_method' => 'pix']);
        foreach ([0 => 'paid', 1 => 'paid', 2 => 'paid', 3 => 'paid'] as $i => $st) {
            $this->ins('invoices', ['user_id' => $owner, 'subscription_id' => $sub, 'plan_id' => $plan, 'number' => 'DEMO-' . str_pad((string) (100 + $i), 5, '0', STR_PAD_LEFT), 'status' => $st, 'cycle' => 'monthly',
                'amount_cents' => 29900, 'currency' => 'BRL', 'description' => 'Plano Business', 'period_start' => now()->subMonths($i), 'period_end' => now()->subMonths($i - 1), 'due_at' => now()->subMonths($i), 'paid_at' => now()->subMonths($i), 'payment_method' => 'pix', 'gateway' => 'demo']);
        }
    }

    // ---- products, companies, knowledge, replies --------------------------------------------------------------------------

    private function commerce(): void
    {
        $u = $this->uid();
        foreach ([['Cesta Café da Manhã', 'CST-01', 189], ['Kit Presente Premium', 'KIT-02', 249], ['Assinatura Mensal de Café', 'ASS-03', 89], ['Caneca Personalizada', 'CAN-04', 59],
            ['Cafeteira Italiana', 'CAF-05', 139], ['Café Especial 250g', 'CAF-06', 42], ['Vale-Presente R$100', 'VAL-07', 100], ['Cesta Corporativa', 'COR-08', 520]] as [$n, $sku, $p]) {
            $this->ids['products'][] = ['id' => $this->ins('products', ['user_id' => $u, 'name' => $n, 'sku' => $sku, 'unit' => 'un', 'price' => $p, 'active' => 1]), 'name' => $n, 'price' => $p];
        }
        foreach ([['Padaria Estrela', 'padariaestrela.com.br', 'Alimentação'], ['Hotel Mirante', 'hotelmirante.com.br', 'Hotelaria'], ['Escritório Vargas & Filhos', 'vargas.adv.br', 'Jurídico'],
            ['Clínica Vida', 'clinicavida.com.br', 'Saúde'], ['Studio Alma', 'studioalma.com.br', 'Beleza']] as [$n, $d, $i]) {
            $this->ids['companies'][] = $this->ins('companies', ['user_id' => $u, 'name' => $n, 'domain' => $d, 'industry' => $i, 'phone' => '5595' . random_int(30000000, 39999999)]);
        }
        foreach ([['Prazo de entrega', 'Entregamos em até 2 dias úteis na cidade e em até 5 dias úteis no resto do estado. O frete é grátis acima de R$ 150.', 'entrega prazo frete'],
            ['Trocas e devoluções', 'Aceitamos troca em até 7 dias após o recebimento, com o produto lacrado. O estorno é feito no mesmo meio de pagamento.', 'troca devolução estorno'],
            ['Formas de pagamento', 'Aceitamos Pix (5% de desconto), cartão em até 6x sem juros e boleto. A confirmação do Pix é imediata.', 'pagamento pix cartão boleto'],
            ['Assinatura mensal', 'A assinatura envia 2 cafés especiais por mês, com cobrança recorrente. Pode ser cancelada a qualquer momento antes da próxima cobrança.', 'assinatura recorrente cancelar'],
            ['Presentes corporativos', 'Fazemos cestas personalizadas com a logo da empresa a partir de 10 unidades. Prazo de produção: 7 dias úteis.', 'corporativo empresa logo cesta']] as [$t, $b, $k]) {
            $this->ins('kb_articles', ['user_id' => $u, 'title' => $t, 'body' => $b, 'keywords' => $k, 'active' => 1, 'uses' => random_int(2, 40), 'created_by' => $u]);
        }
        foreach ([['/oi', 'Saudação', 'Olá! Aqui é da Loja Aurora ☕ Como posso ajudar?'], ['/pix', 'Dados do Pix', 'Nosso Pix é a chave CNPJ 12.345.678/0001-90 (Loja Aurora). Envie o comprovante por aqui que eu confirmo!'],
            ['/prazo', 'Prazo de entrega', 'Entregamos em até 2 dias úteis na cidade e 5 dias no resto do estado. Frete grátis acima de R$ 150.'], ['/troca', 'Política de troca', 'Você pode trocar em até 7 dias após receber, com o produto lacrado.'],
            ['/obrigado', 'Agradecimento', 'Obrigada pela compra! Qualquer dúvida, é só chamar. Bom proveito! 💛'], ['/horario', 'Horário', 'Atendemos de segunda a sexta, das 8h às 18h, e aos sábados das 8h às 12h.']] as [$s, $t, $b]) {
            $this->ins('quick_replies', ['user_id' => $u, 'shortcut' => $s, 'title' => $t, 'body' => $b, 'created_by' => $u, 'uses' => random_int(3, 60)]);
        }
        foreach (['Preço', 'Escolheu o concorrente', 'Sem resposta', 'Prazo de entrega'] as $r) {
            $this->ins('lost_reasons', ['user_id' => $u, 'name' => $r]);
        }
        foreach ([['VIP', '#d4a017'], ['Atacado', '#0d6efd'], ['Reclamação', '#dc3545'], ['Aguardando pagamento', '#fd7e14'], ['Corporativo', '#6f42c1']] as [$n, $c]) {
            $this->ids['tags'][$n] = $this->ins('chat_tags', ['user_id' => $u, 'name' => $n, 'color' => $c]);
        }
        $this->ins('contact_fields', ['user_id' => $u, 'key' => 'aniversario_pet', 'label' => 'Aniversário do pet', 'type' => 'date', 'position' => 1]);
        $this->ins('contact_fields', ['user_id' => $u, 'key' => 'preferencia', 'label' => 'Preferência de café', 'type' => 'select', 'options' => ['Suave', 'Médio', 'Forte'], 'position' => 2]);
        $this->ins('service_hours', ['user_id' => $u, 'timezone' => 'America/Boa_Vista', 'business_days' => [1, 2, 3, 4, 5, 6], 'business_start' => '08:00', 'business_end' => '18:00', 'away_enabled' => 1,
            'away_message' => 'Estamos fora do horário agora, mas respondemos assim que abrirmos. ☕', 'away_every_hours' => 12, 'greeting_enabled' => 1, 'greeting_message' => 'Olá! Seja bem-vindo(a) à Loja Aurora ☕']);
        $this->ins('commerce_settings', ['user_id' => $u, 'payment_instructions' => 'Pix: CNPJ 12.345.678/0001-90 (Loja Aurora). Envie o comprovante aqui no chat.', 'dunning_enabled' => 1, 'dunning_days' => [3, 0, -3]]);
        $this->ins('csat_settings', ['user_id' => $u, 'enabled' => 1, 'scale' => 'csat', 'question' => 'Como foi o atendimento? Responda de 1 a 5.', 'thanks' => 'Obrigada pela avaliação! 💛', 'expire_hours' => 48]);
        $this->ins('sla_settings', ['user_id' => $u, 'enabled' => 1, 'first_response_minutes' => 10, 'escalate_after_minutes' => 30, 'escalate_to' => $this->ids['team']['rafael'], 'reassign' => 0, 'business_only' => 1]);
        $this->ins('stale_deal_settings', ['user_id' => $u, 'enabled' => 1, 'days' => 7]);
        $this->ins('privacy_settings', ['user_id' => $u, 'message_retention_months' => 24, 'inactive_contact_months' => 18, 'mask_pii_for_ai' => 1]);
    }

    // ---- channels ---------------------------------------------------------------------------------------------------------

    private function channels(): void
    {
        $u = $this->uid();
        $this->ids['instance'] = $this->ins('instances', ['user_id' => $u, 'name' => 'Loja Aurora (WhatsApp)', 'instance_name' => 'demo-whatsapp', 'status' => 'connected', 'channel' => 'whatsapp', 'warmup' => 0]);
        $this->ids['instance_tg'] = $this->ins('instances', ['user_id' => $u, 'name' => 'Telegram da Aurora', 'instance_name' => 'demo-telegram', 'status' => 'connected', 'channel' => 'telegram', 'telegram_username' => 'lojaaurora_bot']);
        $this->ids['instance_ig'] = $this->ins('instances', ['user_id' => $u, 'name' => 'Instagram @lojaaurora', 'instance_name' => 'demo-instagram', 'status' => 'connected', 'channel' => 'instagram', 'instagram_username' => 'lojaaurora', 'instagram_id' => 'demo-ig']);
        $this->ids['instance_em'] = $this->ins('instances', ['user_id' => $u, 'name' => 'contato@lojaaurora.com.br', 'instance_name' => 'demo-email', 'status' => 'connected', 'channel' => 'email', 'email_address' => 'contato@lojaaurora.com.br', 'email_from_name' => 'Loja Aurora']);
    }

    // ---- contacts ---------------------------------------------------------------------------------------------------------

    private function contacts(): void
    {
        $u = $this->uid();
        $names = ['Ana Souza', 'Bruno Carvalho', 'Carla Mendonça', 'Daniel Ribeiro', 'Eduarda Lopes', 'Felipe Nogueira', 'Gabriela Torres', 'Henrique Matos', 'Isabela Freitas', 'João Pedro Silva', 'Karina Duarte', 'Leandro Pires',
            'Mariana Azevedo', 'Natália Cunha', 'Otávio Barros', 'Patrícia Gomes', 'Rodrigo Teixeira', 'Sabrina Moura', 'Tiago Andrade', 'Vanessa Rocha', 'Wesley Campos', 'Yasmin Farias', 'Alberto Neves', 'Bianca Leal',
            'Caio Medeiros', 'Débora Fonseca', 'Emerson Paiva', 'Fabiana Siqueira', 'Gustavo Brandão', 'Helena Viana', 'Igor Macedo', 'Juliana Peixoto', 'Kleber Dias', 'Luana Cardoso', 'Marcos Valente', 'Nicole Ramos'];
        $stages = ['lead', 'qualified', 'opportunity', 'customer', 'customer', 'customer', 'churned'];
        foreach ($names as $i => $name) {
            $score = max(5, min(98, 95 - $i * 2 + random_int(-6, 6)));
            $consent = $i % 11 === 10 ? 'revoked' : ($i % 3 === 0 ? 'granted' : 'unknown');
            $this->ids['contacts'][] = $this->ins('contacts', ['user_id' => $u, 'name' => $name, 'contact' => '559599' . str_pad((string) (91000 + $i * 37), 5, '0'), 'email' => \Illuminate\Support\Str::ascii(strtolower(explode(' ', $name)[0])) . $i . '@exemplo.com',
                'status' => 'ativo', 'score' => $score, 'score_updated_at' => now()->subDays(random_int(0, 5)), 'consent_status' => $consent, 'consent_source' => $consent === 'granted' ? 'form' : null,
                'consent_at' => $consent === 'granted' ? now()->subDays(random_int(10, 200)) : null, 'consent_revoked_at' => $consent === 'revoked' ? now()->subDays(12) : null, 'ignore_me' => $consent === 'revoked' ? 1 : 0,
                'lifecycle_stage' => $stages[$i % count($stages)], 'lifecycle_changed_at' => now()->subDays(random_int(1, 90)), 'company_id' => $i < 8 ? $this->ids['companies'][$i % 5] : null,
                'churn_risk' => $i % 6 === 3 ? random_int(55, 90) : random_int(5, 35), 'churn_reasons' => $i % 6 === 3 ? [['text' => 'Sem contato há mais de 45 dias'], ['text' => 'Última avaliação baixa']] : [],
                'churn_updated_at' => now()->subDay(), 'birthday' => $i % 9 === 0 ? now()->addDays(random_int(1, 20))->subYears(30)->toDateString() : null,
                'score_breakdown' => [['label' => 'Respondeu rápido', 'points' => 20], ['label' => 'Comprou antes', 'points' => 30]], 'created_at' => now()->subDays(random_int(5, 200))]);
        }
        $this->ins('contact_segments', ['user_id' => $u, 'name' => 'Clientes VIP (score 80+)', 'filters' => ['score_min' => 80], 'created_by' => $u]);
        $this->ins('contact_segments', ['user_id' => $u, 'name' => 'Sem consentimento', 'filters' => ['consent' => 'unknown'], 'created_by' => $u]);
    }

    // ---- conversations ----------------------------------------------------------------------------------------------------

    private function conversations(): void
    {
        $u = $this->uid();
        $team = $this->ids['team'];
        // [contact index, channel, assignee, unread, tag, needs_human, script [from_me, text, minutes ago]]
        $scripts = [
            [0, 'whatsapp', 'fernanda', 2, 'VIP', null, [[0, 'Oi! Vi no Instagram a Cesta Café da Manhã. Ainda tem para sábado?', 190], [1, 'Oi, Ana! Tem sim 😊 Entrego sábado de manhã. Quer que eu mande o valor?', 185], [0, 'Quero sim! E aceita Pix?', 60], [0, 'Pode ser para o endereço da minha mãe?', 55]]],
            [1, 'whatsapp', 'lucas', 0, 'Aguardando pagamento', null, [[0, 'Bom dia, fechei o Kit Presente Premium. Como pago?', 400], [1, 'Bom dia, Bruno! Nosso Pix é a chave CNPJ 12.345.678/0001-90. R$ 249,00. Pode enviar o comprovante aqui.', 395], [0, 'Feito, segue o comprovante.', 380], [1, 'Recebi! Já separo o seu pedido. Obrigada 💛', 370]]],
            [2, 'whatsapp', 'fernanda', 3, 'Reclamação', 'Cliente pediu para falar com uma pessoa', [[0, 'Meu pedido chegou com a caneca quebrada. Isso é um absurdo!', 120], [0, 'Já é a segunda vez. Quero reembolso ou vou ao Procon.', 118], [0, 'Alguém vai me responder???', 90]]],
            [3, 'whatsapp', 'lucas', 1, null, null, [[0, 'Vocês fazem cesta corporativa com a logo da empresa?', 300], [1, 'Fazemos sim! A partir de 10 unidades, prazo de 7 dias úteis. Quantas você precisa?', 292], [0, 'Umas 40 para o fim de ano. Está caro? Vi uma loja que cobra menos.', 240], [0, 'Preciso falar com meu sócio antes de fechar.', 230]]],
            [4, 'telegram', 'fernanda', 0, null, null, [[0, 'Olá, queria saber o prazo de entrega para Boa Vista', 1500], [1, 'Olá! Na cidade entregamos em até 2 dias úteis, e o frete é grátis acima de R$ 150.', 1495], [0, 'Perfeito, obrigada!', 1490]]],
            [5, 'instagram', 'lucas', 1, null, null, [[0, 'Que linda essa caneca! Dá para personalizar com foto?', 220], [1, 'Dá sim! Mandamos o modelo para você aprovar antes de produzir.', 210], [0, 'Quanto fica?', 35]]],
            [6, 'whatsapp', 'fernanda', 0, 'VIP', null, [[0, 'Adorei a assinatura de café, chegou ontem. Maravilhoso!', 2800], [1, 'Que bom, Gabriela! Fico feliz 💛 Qualquer coisa estamos aqui.', 2790]]],
            [7, 'email', 'lucas', 0, 'Corporativo', null, [[0, 'Prezados, solicito orçamento para 25 cestas corporativas com entrega em 15 dias.', 3000], [1, 'Prezado Henrique, enviamos a proposta em anexo. Ficamos à disposição.', 2900]]],
            [8, 'whatsapp', null, 1, null, null, [[0, 'Oi, vocês ainda vendem o Café Especial 250g?', 25]]],
            [9, 'whatsapp', 'fernanda', 0, null, null, [[0, 'Vou pensar com calma, está um pouco fora do meu orçamento agora.', 4300], [1, 'Sem problema, João! Se quiser, posso verificar uma condição melhor. Me avise 🙂', 4290]]],
            [10, 'whatsapp', 'lucas', 0, null, null, [[1, 'Oi Karina, tudo bem? Faz um tempo que não nos falamos. Posso ajudar com algo?', 6000], [0, 'Oi! Tudo bem sim, estou sem tempo, mas depois te chamo.', 5980]]],
            [11, 'whatsapp', 'fernanda', 0, null, null, [[0, 'A Cafeteira Italiana, vocês têm em estoque?', 700], [1, 'Temos! R$ 139,00. Quer que eu reserve uma?', 690], [0, 'Quero sim, no Pix. Qual a chave?', 685], [1, 'Chave CNPJ 12.345.678/0001-90 😊', 680]]],
        ];
        foreach ($scripts as [$ci, $channel, $agent, $unread, $tag, $human, $msgs]) {
            $contact = $this->ids['contacts'][$ci];
            $inst = match ($channel) { 'telegram' => $this->ids['instance_tg'], 'instagram' => $this->ids['instance_ig'], 'email' => $this->ids['instance_em'], default => $this->ids['instance'] };
            $name = (string) DB::table('contacts')->where('id', $contact)->value('name');
            $phone = (string) DB::table('contacts')->where('id', $contact)->value('contact');
            $jid = match ($channel) { 'telegram' => 'tg:' . (7000 + $ci), 'instagram' => 'ig:' . (8000 + $ci), 'email' => 'mail:' . strtolower(explode(' ', $name)[0]) . '@exemplo.com', default => $phone . '@s.whatsapp.net' };
            $last = end($msgs);
            $chat = $this->ins('chats', ['user_id' => $u, 'instance_id' => $inst, 'remote_jid' => $jid, 'phone' => $channel === 'whatsapp' ? $phone : null, 'contact_id' => $contact, 'name' => $name,
                'unread_count' => $unread, 'archived' => 0, 'last_message_type' => 'text', 'last_message_preview' => mb_substr($last[1], 0, 80), 'last_message_from_me' => $last[0], 'last_message_status' => 'read',
                'last_message_at' => $this->ago($last[2]), 'assigned_to' => $agent ? $team[$agent] : null, 'assigned_at' => $agent ? $this->ago(max(1, $msgs[0][2] - 5)) : null,
                'email_subject' => $channel === 'email' ? 'Orçamento de cestas corporativas' : null, 'needs_human_at' => $human ? $this->ago(88) : null, 'needs_human_reason' => $human,
                'closed_at' => $ci === 6 ? $this->ago(2700) : null]);
            $this->ids['chats'][$ci] = $chat;
            foreach ($msgs as $k => [$fromMe, $text, $min]) {
                $mid = $this->ins('chat_messages', ['chat_id' => $chat, 'instance_id' => $inst, 'user_id' => $u, 'message_id' => 'demo-' . $chat . '-' . $k, 'from_me' => $fromMe, 'type' => 'text', 'body' => $text,
                    'status' => 'read', 'deleted' => 0, 'message_timestamp' => $this->ago($min), 'created_at' => $this->ago($min), 'sent_by' => $fromMe && $agent ? $team[$agent] : null, 'source' => $fromMe ? 'human' : null]);
                $this->ids['msg'][$ci][] = $mid;
            }
            if ($tag) {
                DB::table('chat_tag_links')->insert(['chat_id' => $chat, 'tag_id' => $this->ids['tags'][$tag]]);
            }
        }
        $this->ins('chat_notes', ['user_id' => $u, 'chat_id' => $this->ids['chats'][2], 'author_id' => $team['rafael'], 'body' => 'Cliente com dois problemas seguidos. Priorizar e oferecer reenvio sem custo.']);
        $this->ins('scheduled_messages', ['user_id' => $u, 'chat_id' => $this->ids['chats'][9], 'created_by' => $team['fernanda'], 'body' => 'Oi João! Passando para ver se conseguiu pensar na proposta 🙂', 'send_at' => now()->addDay(), 'cancel_on_reply' => 1, 'status' => 'pending']);
        $this->ins('scheduled_messages', ['user_id' => $u, 'chat_id' => $this->ids['chats'][3], 'created_by' => $team['lucas'], 'body' => 'Olá! Conseguiu falar com seu sócio sobre as cestas?', 'send_at' => now()->addHours(20), 'cancel_on_reply' => 1, 'status' => 'pending']);
    }

    // ---- sales pipeline ---------------------------------------------------------------------------------------------------

    private function pipeline(): void
    {
        $u = $this->uid();
        $team = $this->ids['team'];
        $pipe = $this->ins('pipelines', ['user_id' => $u, 'name' => 'Vendas', 'is_default' => 1]);
        $st = [];
        foreach ([['Novo lead', 'open', '#6c757d'], ['Contato feito', 'open', '#0d6efd'], ['Proposta', 'open', '#6f42c1'], ['Negociação', 'open', '#fd7e14'], ['Ganho', 'won', '#198754'], ['Perdido', 'lost', '#dc3545']] as $i => [$n, $k, $c]) {
            $st[$i] = $this->ins('pipeline_stages', ['user_id' => $u, 'pipeline_id' => $pipe, 'name' => $n, 'kind' => $k, 'color' => $c, 'position' => $i]);
        }
        $p = $this->ids['products'];
        // [title, contact idx, stage idx, value, assignee, expected days, origin, product idxs, closed days ago]
        $deals = [
            ['Cesta Café da Manhã — Ana', 0, 2, 189, 'fernanda', 3, 'Instagram', [0], null], ['Kit Presente — Bruno', 1, 4, 249, 'lucas', null, 'WhatsApp', [1], 2], ['Reposição de canecas — Carla', 2, 3, 177, 'fernanda', 1, 'WhatsApp', [3, 3, 3], null],
            ['Cestas corporativas (40) — Daniel', 3, 3, 20800, 'lucas', 10, 'Indicação', [7], null], ['Caneca personalizada — Felipe', 5, 1, 59, 'lucas', 7, 'Instagram', [3], null], ['Assinatura de café — Gabriela', 6, 4, 89, 'fernanda', null, 'WhatsApp', [2], 40],
            ['Cestas corporativas (25) — Henrique', 7, 2, 13000, 'lucas', 14, 'E-mail', [7], null], ['Café Especial — Isabela', 8, 0, 42, null, 5, 'WhatsApp', [5], null], ['Cesta — João Pedro', 9, 3, 189, 'fernanda', 6, 'WhatsApp', [0], null],
            ['Cafeteira Italiana — Leandro', 11, 3, 139, 'fernanda', 2, 'WhatsApp', [4], null], ['Assinatura — Mariana', 12, 4, 89, 'lucas', null, 'Site', [2], 4], ['Kit Premium — Natália', 13, 4, 498, 'fernanda', null, 'Instagram', [1, 1], 6],
            ['Vale-presente — Otávio', 14, 5, 100, 'lucas', null, 'WhatsApp', [6], 9], ['Cesta Corporativa — Patrícia', 15, 4, 1040, 'lucas', null, 'Indicação', [7, 7], 1], ['Assinatura — Rodrigo', 16, 4, 89, 'fernanda', null, 'WhatsApp', [2], 61],
            ['Kit Premium — Sabrina', 17, 1, 249, 'fernanda', 9, 'Site', [1], null], ['Cesta — Tiago', 18, 5, 189, 'lucas', null, 'Instagram', [0], 15], ['Cesta Corporativa — Larissa', 20, 4, 640, 'fernanda', null, 'Indicação', [7], 40], ['Kit Premium — Murilo', 21, 4, 480, 'lucas', null, 'Instagram', [1, 1], 36], ['Canecas — Vanessa', 19, 2, 295, 'lucas', 4, 'WhatsApp', [3, 3, 3, 3, 3], null],
        ];
        foreach ($deals as $i => [$title, $ci, $s, $value, $agent, $days, $origin, $items, $closed]) {
            $status = $s === 4 ? 'won' : ($s === 5 ? 'lost' : 'open');
            $d = $this->ins('deals', ['user_id' => $u, 'pipeline_id' => $pipe, 'stage_id' => $st[$s], 'contact_id' => $this->ids['contacts'][$ci], 'chat_id' => $this->ids['chats'][$ci] ?? null, 'assigned_to' => $agent ? $team[$agent] : null,
                'title' => $title, 'value' => $value, 'status' => $status, 'lost_reason' => $status === 'lost' ? 'Preço' : null, 'expected_close_date' => $days ? now()->addDays($days)->toDateString() : null, 'origin' => $origin, 'position' => $i,
                'closed_at' => $closed !== null ? now()->subDays($closed) : null, 'created_at' => now()->subDays(($closed ?? 0) + random_int(8, 40)), 'billing_cycle' => $title[0] === 'A' && str_starts_with($title, 'Assinatura') ? 'monthly' : null,
                'renews_at' => str_starts_with($title, 'Assinatura') && $status === 'won' ? now()->addDays(random_int(2, 25))->toDateString() : null]);
            $this->ids['deals'][] = $d;
            $this->ins('deal_stage_entries', ['deal_id' => $d, 'user_id' => $u, 'pipeline_id' => $pipe, 'stage_id' => $st[$s], 'entered_at' => now()->subDays(random_int(0, 6))]);
            foreach (array_count_values($items) as $pi => $qty) {
                $this->ins('deal_items', ['user_id' => $u, 'deal_id' => $d, 'product_id' => $p[$pi]['id'], 'name' => $p[$pi]['name'], 'unit_price' => $p[$pi]['price'], 'quantity' => $qty, 'discount_pct' => 0]);
            }
        }
        // two open deals nobody touched for a while, so the dashboard has something going cold to show
        foreach ([[15, 12], [19, 9]] as [$di, $idle]) {
            \Illuminate\Support\Facades\DB::table('deals')->where('id', $this->ids['deals'][$di])->update(['chat_id' => null, 'updated_at' => now()->subDays($idle)]);
        }
        foreach ([[3, 'Proposta — 40 cestas corporativas', 'sent', 6], [6, 'Proposta — 25 cestas corporativas', 'viewed', 4], [0, 'Proposta — Cesta Café da Manhã', 'accepted', 2], [8, 'Proposta — Kit Premium para equipe', 'sent', 5]] as $i => [$di, $title, $status, $sentAgo]) {
            $this->ins('proposals', ['user_id' => $u, 'deal_id' => $this->ids['deals'][$di], 'number' => 1001 + $i, 'token' => bin2hex(random_bytes(20)), 'title' => $title, 'intro' => 'Olá! Segue a nossa proposta.',
                'terms' => 'Pagamento via Pix ou cartão. Validade de 7 dias.', 'items' => [['name' => 'Cesta Corporativa', 'quantity' => 10, 'unit_price' => 520, 'discount_pct' => 0, 'total' => 5200]], 'total' => 5200, 'valid_until' => now()->addDays(7)->toDateString(), 'status' => $status,
                'sent_at' => now()->subDays($sentAgo), 'viewed_at' => in_array($status, ['viewed', 'accepted'], true) ? now()->subDays(max(1, $sentAgo - 1)) : null, 'answered_at' => $status === 'accepted' ? now()->subHours(5) : null, 'created_by' => $team['lucas']]);
        }
    }

    // ---- tasks, activities, automations, forms ----------------------------------------------------------------------------

    private function work(): void
    {
        $u = $this->uid();
        $team = $this->ids['team'];
        foreach ([['Ligar para o Daniel sobre as 40 cestas', 'lucas', 3, 3, 0], ['Enviar proposta revisada ao Henrique', 'lucas', 6, 1, 1], ['Resolver a caneca quebrada da Carla', 'fernanda', 2, -1, 0], ['Cobrar comprovante do Pix da Ana', 'fernanda', 0, 0, 0],
            ['Retomar contato com a Karina', 'lucas', 10, 5, 0], ['Enviar catálogo de Natal', 'fernanda', 4, 2, 0], ['Conferir estoque de cafeteiras', 'lucas', 11, -3, 0], ['Agradecer a Gabriela pela avaliação', 'fernanda', 6, -5, 1]] as [$t, $a, $ci, $days, $done]) {
            $this->ins('tasks', ['user_id' => $u, 'title' => $t, 'assigned_to' => $team[$a], 'created_by' => $u, 'contact_id' => $this->ids['contacts'][$ci], 'chat_id' => $this->ids['chats'][$ci] ?? null, 'due_at' => now()->addDays($days)->setTime(10, 0),
                'done_at' => $done ? now()->subDay() : null, 'done_by' => $done ? $team[$a] : null]);
        }
        foreach ([['call', 'Ligação de qualificação', 3], ['meeting', 'Reunião de apresentação da proposta', 6], ['note', 'Cliente prefere entrega aos sábados', 0], ['email', 'Orçamento enviado por e-mail', 7]] as [$type, $note, $ci]) {
            $this->ins('activities', ['user_id' => $u, 'contact_id' => $this->ids['contacts'][$ci], 'type' => $type, 'outcome' => 'done', 'notes' => $note, 'duration_min' => $type === 'call' ? 12 : null, 'occurred_at' => now()->subDays(random_int(0, 6)), 'created_by' => $team['lucas']]);
        }
        $a1 = $this->ins('automations', ['user_id' => $u, 'name' => 'Boas-vindas a novos leads', 'active' => 1, 'trigger' => 'contact.created', 'conditions' => [], 'actions' => [['type' => 'create_task', 'title' => 'Dar boas-vindas ao novo contato']], 'runs' => 48, 'last_run_at' => now()->subHours(3)]);
        $this->ins('automations', ['user_id' => $u, 'name' => 'Avisar quando negócio ganho', 'active' => 1, 'trigger' => 'deal.won', 'conditions' => [], 'actions' => [['type' => 'notify', 'message' => 'Venda fechada! 🎉']], 'runs' => 17, 'last_run_at' => now()->subDay()]);
        $this->ins('automations', ['user_id' => $u, 'name' => 'Palavra "preço" cria tarefa', 'active' => 0, 'trigger' => 'message.keyword', 'conditions' => [['field' => 'keyword', 'value' => 'preço']], 'actions' => [['type' => 'create_task', 'title' => 'Enviar tabela de preços']], 'runs' => 0]);
        $this->ins('automation_runs', ['user_id' => $u, 'automation_id' => $a1, 'subject' => 'Contato Yasmin Farias', 'status' => 'ok', 'detail' => 'Tarefa criada', 'created_at' => now()->subHours(3)]);
        $seq = $this->ins('sequences', ['user_id' => $u, 'name' => 'Pós-venda (3 etapas)', 'active' => 1]);
        foreach ([[1440, 'Oi! Seu pedido chegou direitinho? 😊'], [4320, 'Se gostou, que tal conhecer nossa assinatura de café?'], [10080, 'Passando para agradecer a preferência 💛']] as $i => [$delay, $body]) {
            $this->ins('sequence_steps', ['sequence_id' => $seq, 'position' => $i, 'delay_minutes' => $delay, 'body' => $body]);
        }
        $this->ins('sequence_enrollments', ['user_id' => $u, 'sequence_id' => $seq, 'chat_id' => $this->ids['chats'][1], 'enrolled_by' => $u, 'next_position' => 1, 'next_at' => now()->addDay(), 'status' => 'active']);
        $form = $this->ins('contact_forms', ['user_id' => $u, 'name' => 'Peça um orçamento', 'public_key' => 'demoorcamento', 'title' => 'Peça seu orçamento', 'description' => 'Conte o que você precisa e respondemos em minutos.',
            'fields' => [['key' => 'name', 'label' => 'Nome', 'required' => true], ['key' => 'phone', 'label' => 'WhatsApp', 'required' => true], ['key' => 'message', 'label' => 'O que você procura?']], 'submit_label' => 'Enviar',
            'success_message' => 'Recebemos! Já já entramos em contato.', 'instance_id' => $this->ids['instance'], 'active' => 1, 'submissions_count' => 3, 'consent_text' => 'Aceito receber mensagens da Loja Aurora.']);
        foreach (['Vanessa Rocha', 'Wesley Campos', 'Yasmin Farias'] as $i => $n) {
            $this->ins('contact_form_submissions', ['contact_form_id' => $form, 'user_id' => $u, 'contact_id' => $this->ids['contacts'][19 + $i], 'data' => ['name' => $n, 'message' => 'Quero uma cesta para presente'], 'origin' => 'https://lojaaurora.com.br', 'delivery' => 'whatsapp', 'status' => 'new']);
        }
        $this->ins('booking_settings', ['user_id' => $u, 'enabled' => 1, 'slug' => 'aurora', 'title' => 'Agende uma degustação', 'description' => 'Venha provar nossos cafés especiais.', 'duration_minutes' => 30, 'min_notice_hours' => 4, 'max_days' => 30]);
        foreach ([[2, 'Degustação — Daniel Ribeiro'], [3, 'Degustação — Eduarda Lopes']] as $i => [$d, $n]) {
            $this->ins('bookings', ['user_id' => $u, 'contact_id' => $this->ids['contacts'][$i + 3], 'name' => explode(' — ', $n)[1], 'phone' => '5595991000000', 'starts_at' => now()->addDays($d)->setTime(15, 0), 'ends_at' => now()->addDays($d)->setTime(15, 30), 'status' => 'confirmed', 'token' => bin2hex(random_bytes(8))]);
        }
        $this->ins('outbound_webhooks', ['user_id' => $u, 'name' => 'ERP da loja', 'url' => 'https://erp.exemplo.com/hooks/sama', 'secret' => 'demo-secret', 'events' => ['deal.won', 'message.received'], 'active' => 1, 'failures' => 0, 'last_delivery_at' => now()->subHours(2)]);
        // service quality of the team
        foreach ([[0, 'fernanda', 5], [1, 'lucas', 4], [4, 'fernanda', 5], [6, 'fernanda', 5], [3, 'lucas', 3], [2, 'fernanda', 2], [11, 'fernanda', 4]] as [$ci, $a, $score]) {
            $this->ins('csat_surveys', ['user_id' => $u, 'chat_id' => $this->ids['chats'][$ci], 'agent_id' => $team[$a], 'scale' => 'csat', 'status' => 'answered', 'score' => $score, 'sent_at' => now()->subDays(random_int(1, 20)), 'answered_at' => now()->subDays(random_int(0, 19))]);
        }
        foreach ([[2, 'fernanda', 42, 1], [0, 'fernanda', 3, 0], [3, 'lucas', 8, 0]] as [$ci, $a, $min, $res]) {
            $this->ins('sla_events', ['user_id' => $u, 'chat_id' => $this->ids['chats'][$ci], 'inbound_message_id' => $this->ids['msg'][$ci][0], 'kind' => $min > 30 ? 'escalated' : 'warned', 'assigned_to' => $team[$a], 'waited_minutes' => $min, 'resolved_at' => $res ? now()->subHour() : null]);
        }
        foreach ([['deals_won', 0, 12], ['won_value', 0, 4500], ['won_value', 'fernanda', 2000], ['won_value', 'lucas', 3500]] as [$metric, $m, $target]) {
            $this->ins('team_goals', ['user_id' => $u, 'member_id' => $m ? $team[$m] : 0, 'metric' => $metric, 'target' => $target]);
        }
    }

    // ---- campaigns ----------------------------------------------------------------------------------------------------------

    private function campaigns(): void
    {
        $u = $this->uid();
        $team = $this->ids['team'];
        $defs = [['Black Friday 2026', 'approved', 'Black Friday na Aurora! 🖤 Cestas com 15% de desconto só hoje. Peça aqui: https://lojaaurora.com.br/bf', 24, 18, 5], ['Dia das Mães', 'approved', 'Presenteie quem você ama com a nossa Cesta Café da Manhã ☕ https://lojaaurora.com.br/maes', 30, 28, 7],
            ['Natal 2026', 'pending', 'O Natal chegou! Conheça nossas cestas e kits de presente 🎄 https://lojaaurora.com.br/natal', 0, 0, 0], ['Reativação de clientes', 'draft', 'Sentimos sua falta! Volte e ganhe 10% no próximo pedido ☕', 0, 0, 0]];
        foreach ($defs as $i => [$name, $status, $text, $sent, $ok, $err]) {
            $c = $this->ins('campaign', ['user_id' => $u, 'name' => $name, 'created_at' => now()->subDays(40 - $i * 10)]);
            $item = $this->ins('campaign_item', ['user_id' => $u, 'campaign_id' => $c, 'name' => 'Mensagem principal', 'text' => $text, 'welcome_enabled' => 0, 'approval_status' => $status === 'draft' ? null : $status,
                'submitted_by' => $team['camila'], 'approved_by' => $status === 'approved' ? $team['beatriz'] : null, 'approved_at' => $status === 'approved' ? now()->subDays(30 - $i * 8) : null, 'audience_count' => $sent, 'launched_at' => $status === 'approved' ? now()->subDays(28 - $i * 10) : null]);
            for ($j = 0; $j < $sent; $j++) {
                $this->ins('whatsapp_job', ['message_id' => 'demo-' . $item . '-' . $j, 'contact_id' => $this->ids['contacts'][$j % count($this->ids['contacts'])], 'instance_id' => $this->ids['instance'], 'campaign_id' => $c, 'campaign_item_id' => $item,
                    'endpoint' => 'sendText', 'status' => $j < $ok ? 'processado' : 'erro', 'evolution_status' => $j < $ok ? 'DELIVERY_ACK' : 'ERROR', 'tentativas' => 1, 'erro_mensagem' => $j < $ok ? null : 'Número sem WhatsApp', 'user_id' => $u,
                    'created_at' => now()->subDays(28 - $i * 10), 'updated_at' => now()->subDays(28 - $i * 10)]);
            }
            $this->ids['campaign'][] = ['id' => $c, 'item' => $item];
        }
    }

    // ---- copilot ------------------------------------------------------------------------------------------------------------

    private function copilot(): void
    {
        $u = $this->uid();
        $team = $this->ids['team'];
        $ch = $this->ids['chats'];
        $ms = $this->ids['msg'];
        $this->ins('ai_profiles', ['user_id' => $u, 'instance_id' => $this->ids['instance'], 'name' => 'Assistente Aurora', 'enabled' => 1, 'provider' => 'groq', 'model' => 'llama-3.3-70b-versatile', 'api_key' => \Illuminate\Support\Facades\Crypt::encryptString('demo-not-a-real-key'), 'temperature' => 0.5, 'max_tokens' => 400,
            'system_prompt' => 'Você é o assistente da Loja Aurora. Seja simpático, objetivo e nunca invente preços.', 'use_knowledge' => 1]);
        $this->ins('copilot_settings', ['user_id' => $u, 'followup_enabled' => 1, 'require_approval' => 1, 'max_per_day' => 20, 'max_per_contact' => 2, 'min_silence_hours' => 24, 'quiet_start' => 20, 'quiet_end' => 8, 'max_discount_pct' => 5, 'min_chance' => 20,
            'instructions' => 'Tom caloroso, frases curtas.', 'auto_transcribe' => 1, 'track_links' => 1, 'agent_language' => 'pt_BR', 'smart_timing' => 1, 'urgency_alerts' => 1, 'read_proofs' => 1, 'sentiment_alerts' => 1,
            'competitors' => "Café do Vale\nMimos & Cia", 'digest_frequency' => 'daily', 'track_objections' => 1]);
        // drafts waiting for approval
        $this->ins('copilot_actions', ['user_id' => $u, 'chat_id' => $ch[9], 'deal_id' => $this->ids['deals'][8], 'kind' => 'followup', 'body' => 'Oi João! Conseguiu pensar na cesta? Posso reservar uma para você 🙂', 'status' => 'pending']);
        $this->ins('copilot_actions', ['user_id' => $u, 'chat_id' => $ch[3], 'deal_id' => $this->ids['deals'][3], 'kind' => 'followup', 'body' => 'Daniel, passando para saber se seu sócio já viu a proposta das cestas.', 'status' => 'pending']);
        $this->ins('copilot_actions', ['user_id' => $u, 'chat_id' => $ch[10], 'kind' => 'reengage', 'body' => 'Oi Karina! Faz um tempinho 💛 Chegaram novidades de café. Posso te contar?', 'status' => 'pending']);
        $this->ins('copilot_actions', ['user_id' => $u, 'chat_id' => $ch[1], 'kind' => 'followup', 'body' => 'Oi Bruno! Seu pedido saiu hoje para entrega.', 'status' => 'sent', 'decided_by' => $team['fernanda'], 'decided_at' => now()->subDays(2)]);
        $this->ins('chat_summaries', ['user_id' => $u, 'chat_id' => $ch[3], 'summary' => 'Daniel quer 40 cestas corporativas para o fim de ano, comparou preço com outra loja e precisa falar com o sócio.', 'sentiment' => 'neutral', 'objections' => ['preço', 'decisão do sócio'],
            'next_action' => 'Enviar proposta com condição de volume e marcar retorno em 2 dias.', 'suggested_reply' => 'Daniel, para 40 unidades consigo uma condição especial. Posso enviar hoje?', 'generated_at' => now()->subHours(4)]);
        // sentiment, urgency, objections, competitors
        foreach ([[2, -2, -1, 'down', 'Irritada com a caneca quebrada e ameaça ir ao Procon'], [3, -1, 0, 'down', 'Preocupado com preço'], [0, 1, 1, 'flat', 'Animada com a compra'], [6, 2, 1, 'up', 'Encantada com a assinatura'], [9, -1, -1, 'flat', 'Hesitante pelo orçamento']] as [$ci, $s, $p, $t, $sum]) {
            $this->ins('chat_sentiments', ['user_id' => $u, 'chat_id' => $ch[$ci], 'score' => $s, 'previous_score' => $p, 'trend' => $t, 'summary' => $sum, 'last_message_id' => max($ms[$ci])]);
        }
        $this->ins('urgency_alerts', ['user_id' => $u, 'chat_id' => $ch[2], 'message_id' => $ms[2][1], 'score' => 80, 'level' => 'high', 'reasons' => ['legal', 'anger']]);
        foreach ([[3, 3, 'price', 'Está caro? Vi uma loja que cobra menos.'], [3, 3, 'authority', 'Preciso falar com meu sócio antes de fechar.'], [9, 0, 'budget', 'Está um pouco fora do meu orçamento agora.'], [9, 0, 'think', 'Vou pensar com calma'], [5, 2, 'price', 'Quanto fica?']] as [$ci, $mi, $cat, $snip]) {
            $this->ins('objections', ['user_id' => $u, 'chat_id' => $ch[$ci], 'message_id' => $ms[$ci][$mi], 'contact_id' => $this->ids['contacts'][$ci], 'category' => $cat, 'snippet' => $snip]);
        }
        $this->ins('competitor_mentions', ['user_id' => $u, 'chat_id' => $ch[3], 'message_id' => $ms[3][2], 'contact_id' => $this->ids['contacts'][3], 'competitor' => 'Café do Vale', 'snippet' => 'Vi que o Café do Vale cobra menos pelas cestas.']);
        $this->ins('competitor_mentions', ['user_id' => $u, 'chat_id' => $ch[9], 'message_id' => $ms[9][0], 'contact_id' => $this->ids['contacts'][9], 'competitor' => 'Mimos & Cia', 'snippet' => 'A Mimos & Cia tem um kit parecido mais em conta.']);
        foreach ([[0, 'fernanda', 5, 5, 4, 'Atendimento atencioso e claro', []], [1, 'lucas', 4, 4, 5, 'Resolveu o pagamento rápido', []], [2, 'fernanda', 3, 2, 2, 'Demora para responder uma reclamação', ['Cliente ficou sem resposta por mais de 30 minutos']], [3, 'lucas', 4, 3, 3, 'Poderia ter oferecido condição de volume', ['Não respondeu a objeção de preço']]] as [$ci, $a, $c1, $c2, $c3, $sum, $iss]) {
            $this->ins('chat_qa', ['user_id' => $u, 'chat_id' => $ch[$ci], 'agent_id' => $team[$a], 'score' => round(($c1 + $c2 + $c3) / 3, 1), 'courtesy' => $c1, 'clarity' => $c2, 'resolution' => $c3, 'summary' => $sum, 'issues' => $iss, 'last_message_id' => max($ms[$ci])]);
        }
        // payment proofs and call notes
        $this->ins('payment_proofs', ['user_id' => $u, 'chat_id' => $ch[1], 'message_id' => $ms[1][2], 'is_proof' => 1, 'amount' => 249.00, 'currency' => 'BRL', 'paid_on' => now()->toDateString(), 'payer' => 'Bruno Carvalho', 'bank' => 'Nubank', 'reference' => 'E0000DEMO01', 'confidence' => 'high', 'deal_id' => $this->ids['deals'][1], 'match' => 'exact', 'status' => 'pending']);
        $this->ins('call_notes', ['user_id' => $u, 'contact_id' => $this->ids['contacts'][3], 'chat_id' => $ch[3], 'title' => 'Ligação com Daniel — cestas corporativas', 'source' => 'text', 'transcript' => 'Conversamos sobre as 40 cestas…',
            'summary' => 'Daniel precisa de 40 cestas até 15/12, orçamento de até R$ 20 mil, decisão depende do sócio.', 'decisions' => ['Enviar proposta com personalização da logo'], 'action_items' => [['owner' => 'us', 'title' => 'Enviar proposta até quinta', 'due_in_days' => 2], ['owner' => 'customer', 'title' => 'Falar com o sócio', 'due_in_days' => null]], 'tasks_created' => 1]);
        // links, digests, usage, ai log
        $l = $this->ins('tracked_links', ['user_id' => $u, 'code' => 'bf2026', 'url' => 'https://lojaaurora.com.br/bf', 'label' => 'Black Friday', 'campaign_id' => $this->ids['campaign'][0]['id'], 'clicks' => 11, 'first_clicked_at' => now()->subDays(20), 'last_clicked_at' => now()->subDays(2)]);
        for ($i = 0; $i < 11; $i++) {
            $this->ins('link_clicks', ['link_id' => $l, 'visitor' => hash('sha256', 'visitante' . ($i % 7)), 'agent' => 'Mozilla/5.0 (iPhone)', 'created_at' => now()->subDays(random_int(2, 20))]);
        }
        $this->ins('digests', ['user_id' => $u, 'period' => 'daily', 'data' => ['period' => 'daily', 'days' => 1, 'won' => ['count' => 2, 'total_value' => 338], 'waiting' => ['count' => 3], 'overdue_tasks' => ['count' => 2]], 'created_at' => now()->subDay()]);
        $this->ins('crm_questions', ['user_id' => $u, 'asked_by' => $u, 'question' => 'Quais negócios têm mais chance de fechar?', 'queries' => ['top_leads'], 'answer' => 'Os três com maior chance são a cesta da Ana, a cafeteira do Leandro e as canecas da Carla.']);
        foreach (range(1, 40) as $i) {
            $this->ins('ai_usage', ['user_id' => $u, 'kind' => ['reply', 'copilot_followup', 'copilot_qa', 'copilot_sentiment'][$i % 4], 'provider' => 'groq', 'model' => 'llama-3.3-70b-versatile', 'tokens_in' => random_int(300, 900), 'tokens_out' => random_int(40, 200), 'created_at' => now()->subDays(random_int(0, 25))]);
        }
        $this->ins('ai_disclosures', ['user_id' => $u, 'provider' => 'groq', 'model' => 'llama-3.3-70b-versatile', 'chars' => 1840, 'masked' => 6]);
        $this->ins('knowledge_sources', ['user_id' => $u, 'type' => 'text', 'title' => 'Catálogo da Loja Aurora', 'content' => 'Cestas, kits, canecas e cafés especiais.', 'status' => 'ready', 'chunks_count' => 6, 'last_indexed_at' => now()->subDays(3)]);
    }

    // ---- platform -----------------------------------------------------------------------------------------------------------

    private function platform(): void
    {
        $u = $this->uid();
        $owner = User::find($u);
        foreach ([['Venda fechada: Kit Presente — Bruno', 'success'], ['Cliente pediu para falar com uma pessoa: Carla Mendonça', 'warning'], ['Tarefa vencendo: Ligar para o Daniel', 'info']] as [$msg, $type]) {
            DB::table('notifications')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'App\\Notifications\\AutomationNotice', 'notifiable_type' => User::class, 'notifiable_id' => $u,
                'data' => json_encode(['title' => 'Aurora', 'message' => $msg, 'type' => $type, 'url' => '/']), 'created_at' => now()->subMinutes(random_int(5, 600)), 'updated_at' => now()]);
        }
        foreach ([['Alterou o papel de Lucas Prado', 'PUT', 'team/lucas'], ['Aprovou a campanha Black Friday 2026', 'POST', 'approvals'], ['Conectou o Instagram @lojaaurora', 'POST', 'channels/instagram']] as $i => [$a, $m, $path]) {
            $this->ins('audit_logs', ['user_id' => $u, 'actor_id' => $this->ids['team']['rafael'], 'actor_name' => 'Rafael Lima', 'action' => $a, 'method' => $m, 'path' => $path, 'ip' => '203.0.113.' . (10 + $i), 'created_at' => now()->subDays($i + 1)]);
        }
        $this->ins('usage_counters', ['user_id' => $u, 'metric' => 'ai_replies', 'period' => now()->format('Y-m'), 'used' => 212]);
        $this->ins('insight_reports', ['user_id' => $u, 'business_type' => 'ecommerce', 'period_days' => 30, 'model' => 'demo', 'summary' => 'O mês teve 18 vendas, com destaque para cestas corporativas. A taxa de resposta subiu 9%.', 'blocks' => [], 'data' => [], 'status' => 'ready', 'created_by' => $u]);
    }
}
