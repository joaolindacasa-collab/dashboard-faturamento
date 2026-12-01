<?php

namespace App\Console\Commands;

use App\Services\Tiny\TinyClient;
use Illuminate\Console\Command;

/**
 * Consulta o custo médio (precos.precoCustoMedio) de produtos no Tiny por SKU.
 * Uso pontual via aba Commands do Laravel Cloud — reusa os tokens OAuth do app.
 *
 *   php artisan tiny:custos "LCCAADOM,LCMANTANIA" --company=linda
 *   php artisan tiny:custos "A,B,C,..." --company=linda --compact   (saída agrupada)
 *
 * Normal: uma linha por SKU — sku;id;custo_medio;preco_custo;descricao
 * Compacto (--compact): "SKU=custo" agrupados (--per por linha), fácil de ler em lote.
 *   NF = não encontrado · ERR = erro na consulta.
 */
class TinyCustosCommand extends Command
{
    protected $signature = 'tiny:custos {skus : SKUs separados por vírgula} {--company=linda} {--throttle=1100 : ms entre chamadas} {--compact : saída agrupada SKU=custo} {--per=4 : SKUs por linha no modo compacto}';

    protected $description = 'Consulta o custo médio de produtos no Tiny por SKU (precoCustoMedio).';

    public function handle(TinyClient $client): int
    {
        $company = (string) $this->option('company');
        $throttle = max(0, (int) $this->option('throttle')) * 1000; // ms -> µs
        $compact = (bool) $this->option('compact');
        $per = max(1, (int) $this->option('per'));

        $skus = collect(preg_split('/[\s,;]+/', (string) $this->argument('skus')))
            ->map(fn ($s) => trim($s))->filter()->unique()->values();

        if ($skus->isEmpty()) {
            $this->error('Nenhum SKU informado.');

            return self::FAILURE;
        }

        if (! $compact) {
            $this->line('sku;id;custo_medio;preco_custo;descricao'); // cabeçalho parseável
        }

        $found = 0;
        $missing = 0;
        $errors = 0;
        $buf = [];
        $flush = function () use (&$buf): void {
            if ($buf) {
                $this->line(implode('   ', $buf));
                $buf = [];
            }
        };

        foreach ($skus as $i => $sku) {
            $val = 'ERR'; // valor pro modo compacto
            try {
                $resp = $client->get($company, '/produtos?'.http_build_query(['codigo' => $sku, 'limit' => 50]));
                $itens = $resp['itens'] ?? [];
                // Match EXATO do SKU (o filtro codigo pode trazer parciais); senão o 1º.
                $item = collect($itens)->first(fn ($it) => (string) ($it['sku'] ?? '') === $sku) ?? ($itens[0] ?? null);

                if (! $item) {
                    $missing++;
                    $val = 'NF';
                    if (! $compact) {
                        $this->line($sku.';;;;NAO_ENCONTRADO');
                    }
                } else {
                    $cm = $item['precos']['precoCustoMedio'] ?? null;
                    $pc = $item['precos']['precoCusto'] ?? null;
                    $cmS = $cm === null ? '' : number_format((float) $cm, 2, '.', '');
                    $pcS = $pc === null ? '' : number_format((float) $pc, 2, '.', '');
                    $val = $cmS === '' ? '0.00' : $cmS;
                    $found++;
                    if (! $compact) {
                        $desc = preg_replace('/[\r\n;]+/', ' ', (string) ($item['descricao'] ?? ''));
                        $this->line("{$sku};".($item['id'] ?? '').";{$cmS};{$pcS};{$desc}");
                    }
                }
            } catch (\Throwable $e) {
                $msg = preg_replace('/[\r\n;]+/', ' ', $e->getMessage());
                $errors++;
                $val = 'ERR';
                if (! $compact) {
                    $this->line("{$sku};;;;ERRO: {$msg}");
                }
                // 403 logo de cara = escopo do token não libera /produtos: aborta pra não martelar.
                if ($errors === 1 && $found === 0 && str_contains($msg, 'HTTP 403')) {
                    $this->error('HTTP 403 na 1ª consulta — o escopo do token provavelmente não libera /produtos. Abortando.');

                    return self::FAILURE;
                }
            }

            if ($compact) {
                $buf[] = "{$sku}={$val}";
                if (count($buf) >= $per) {
                    $flush();
                }
            }

            if ($throttle > 0 && $i < $skus->count() - 1) {
                usleep($throttle);
            }
        }

        if ($compact) {
            $flush();
        }

        $this->info("Encontrados: {$found}  ·  Não encontrados: {$missing}  ·  Erros: {$errors}");

        return self::SUCCESS;
    }
}
