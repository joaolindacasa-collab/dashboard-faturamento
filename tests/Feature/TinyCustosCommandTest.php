<?php

namespace Tests\Feature;

use App\Models\TinyToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TinyCustosCommandTest extends TestCase
{
    use RefreshDatabase;

    private function fakeTiny(): void
    {
        config([
            'tiny.companies.linda.client_id' => 'cid',
            'tiny.companies.linda.client_secret' => 'sec',
        ]);
        TinyToken::create([
            'company' => 'linda', 'refresh_token' => 'r', 'access_token' => 'a',
            'access_expires_at' => now()->addHour(), 'refreshed_at' => now(),
        ]);
        Http::fake([
            '*accounts.tiny.com.br*' => Http::response(['access_token' => 'live', 'expires_in' => 3600], 200),
            '*codigo=LCCAADOM*' => Http::response(['itens' => [[
                'id' => 123, 'sku' => 'LCCAADOM', 'descricao' => 'Capa Domus 45x45',
                'precos' => ['precoCusto' => 10.5, 'precoCustoMedio' => 12.34],
            ]]], 200),
            '*codigo=NAOEXISTE*' => Http::response(['itens' => []], 200),
        ]);
    }

    public function test_traz_custo_medio_por_sku_e_marca_nao_encontrado(): void
    {
        $this->fakeTiny();

        $this->artisan('tiny:custos', ['skus' => 'LCCAADOM,NAOEXISTE', '--company' => 'linda', '--throttle' => 0])
            ->expectsOutput('sku;id;custo_medio;preco_custo;descricao')
            ->expectsOutput('LCCAADOM;123;12.34;10.50;Capa Domus 45x45')
            ->expectsOutput('NAOEXISTE;;;;NAO_ENCONTRADO')
            ->assertSuccessful();
    }

    public function test_modo_compacto_agrupa_sku_igual_custo(): void
    {
        $this->fakeTiny();

        $this->artisan('tiny:custos', ['skus' => 'LCCAADOM,NAOEXISTE', '--company' => 'linda', '--throttle' => 0, '--compact' => true, '--per' => 4])
            ->expectsOutput('LCCAADOM=12.34   NAOEXISTE=NF')
            ->assertSuccessful();
    }
}
