<?php

namespace App\Services\Contacts;

use App\Models\Company;
use App\Services\Rag\PublicUrl;
use Illuminate\Support\Facades\Http;

/** Completes a company from public data: the CNPJ registry (BrasilAPI) and its own website. Only empty fields are filled. */
class CompanyEnricher
{
    /** @return array<string,string> the fields that were filled */
    public function enrich(Company $company, ?string $cnpj = null): array
    {
        $found = [];
        $cnpj = preg_replace('/\D+/', '', (string) ($cnpj ?: $company->tax_id));
        abort_if($cnpj !== '' && strlen($cnpj) !== 14, 422, __('A CNPJ has 14 digits.'));
        abort_if($cnpj === '' && !$company->domain, 422, __('Enter the company website or CNPJ first.'));

        if ($cnpj !== '') {
            $r = Http::timeout(15)->acceptJson()->get(rtrim((string) config('services.brasilapi.url', 'https://brasilapi.com.br'), '/') . '/api/cnpj/v1/' . $cnpj);
            abort_unless($r->successful(), 422, __('CNPJ not found or the registry is unavailable.'));
            $found = ['tax_id' => $cnpj, 'phone' => preg_replace('/\D+/', '', (string) $r->json('ddd_telefone_1')), 'industry' => $r->json('cnae_fiscal_descricao'),
                'address' => trim(implode(', ', array_filter([$r->json('logradouro'), $r->json('numero'), $r->json('bairro')]))),
                'city' => trim(implode(' - ', array_filter([$r->json('municipio'), $r->json('uf')])))];
            $legal = trim((string) ($r->json('nome_fantasia') ?: $r->json('razao_social')));
        }
        $description = $company->domain ? $this->siteDescription($company->domain) : null;

        $filled = [];
        $limits = ['tax_id' => 20, 'phone' => 40, 'industry' => 80, 'address' => 255, 'city' => 120];
        foreach ($limits as $field => $max) {
            $value = mb_substr(trim((string) ($found[$field] ?? '')), 0, $max);
            if ($value !== '' && !$company->{$field}) {
                $company->{$field} = $filled[$field] = $value;
            }
        }
        $notes = array_filter([isset($legal) && $legal !== '' && mb_stripos((string) $company->notes, $legal) === false ? $legal : null,
            $description && mb_stripos((string) $company->notes, $description) === false ? $description : null]);
        if ($notes) {
            $filled['notes'] = implode("\n", $notes);
            $company->notes = trim($company->notes . "\n" . $filled['notes']);
        }
        $company->save();

        return $filled;
    }

    private function siteDescription(string $domain): ?string
    {
        $url = 'https://' . strtolower(trim(preg_replace('~^https?://|/.*$~i', '', trim($domain))));
        try {
            for ($hop = 0; $hop < 3; $hop++) {
                if (!PublicUrl::allowed($url)) {
                    return null; // never the server's own network
                }
                $r = Http::timeout(10)->withoutRedirecting()->withHeaders(['User-Agent' => 'SAMA-Enrich-Bot/1.0', 'Accept' => 'text/html'])->get($url);
                if ($r->redirect() && str_starts_with((string) $r->header('Location'), 'http')) {
                    $url = $r->header('Location');
                    continue;
                }
                $html = substr((string) $r->body(), 0, 200000);
                if (!$r->successful() || !(preg_match('~<meta[^>]+name=["\']description["\'][^>]+content=(["\'])(.*?)\1~is', $html, $m) || preg_match('~<title[^>]*>()(.*?)</title>~is', $html, $m))) {
                    return null;
                }
                $text = trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'))));

                return mb_check_encoding($text, 'UTF-8') && $text !== '' ? mb_substr($text, 0, 300) : null;
            }
        } catch (\Throwable $e) {
        }

        return null;
    }
}
