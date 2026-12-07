<?php

namespace Modules\Faturacao\Support;

use Illuminate\Support\Facades\Schema;
use Modules\Core\Models\Empresa;

/**
 * Resolve preferências fiscais por tenant sem alterar o catálogo legal global.
 * Os valores guardados em empresas.configuracoes são preferências operacionais,
 * nunca substituem as validações centrais nem a confirmação da AGT.
 */
final class ConfiguracaoFiscalEmpresa
{
    /** @return array<string, mixed> */
    public static function obter(int $empresaId): array
    {
        $catalogo = (array) config('faturacao.motivos_isencao', []);
        $codigosElegiveis = array_keys(array_filter(
            $catalogo,
            fn (array $motivo) => in_array($motivo['tipo'] ?? null, ['ISE', 'NS'], true),
        ));

        // Alguns testes isolados do módulo Faturação não carregam as migrações do Core.
        // Nesse cenário, usa-se apenas o catálogo global; em produção a tabela existe.
        $empresa = Schema::hasTable('empresas')
            ? Empresa::withoutGlobalScopes()->find($empresaId)
            : null;
        $configuracao = (array) data_get($empresa?->configuracoes, 'faturacao', []);

        return [
            'regime_iva' => $configuracao['regime_iva'] ?? 'geral',
            'taxa_iva_padrao' => (string) ($configuracao['taxa_iva_padrao'] ?? config('faturacao.taxa_iva_geral')),
            'motivos_isencao_ativos' => array_values($configuracao['motivos_isencao_ativos'] ?? $codigosElegiveis),
            'saft_tax_entity' => trim((string) ($configuracao['saft_tax_entity'] ?? '')) ?: null,
            'saft_autofaturacao' => array_key_exists('saft_autofaturacao', $configuracao) ? (bool) $configuracao['saft_autofaturacao'] : null,
            'saft_iva_caixa' => array_key_exists('saft_iva_caixa', $configuracao) ? (bool) $configuracao['saft_iva_caixa'] : null,
            'saft_faturacao_terceiros' => array_key_exists('saft_faturacao_terceiros', $configuracao) ? (bool) $configuracao['saft_faturacao_terceiros'] : null,
            'saft_retencao_iva_terceiros' => array_key_exists('saft_retencao_iva_terceiros', $configuracao) ? (bool) $configuracao['saft_retencao_iva_terceiros'] : null,
        ];
    }

    public static function regime(int $empresaId): string
    {
        return strtolower(trim((string) self::obter($empresaId)['regime_iva']));
    }

    public static function regimeSuportadoParaEmissao(int $empresaId): bool
    {
        return self::regime($empresaId) === 'geral';
    }

    /**
     * Impede que regimes com apuramento e menções próprios sejam tratados
     * como IVA liquidado por linha. A implementação actual só suporta o Geral.
     */
    public static function garantirRegimeGeral(int $empresaId): void
    {
        $regime = self::regime($empresaId);

        if ($regime === 'geral') {
            return;
        }

        $mensagem = match ($regime) {
            'simplificado' => 'O Regime Simplificado não liquida IVA nas linhas das facturas: o imposto é apurado sobre o volume de negócios efectivamente recebido e exige menção própria. Este regime ainda não está implementado no módulo.',
            'exclusao' => 'O Regime de Exclusão exige menção e tratamento fiscal próprios; não pode ser representado como uma linha isenta comum. Este regime ainda não está implementado no módulo.',
            'transitorio' => 'O Regime Transitório exige enquadramento e tratamento fiscal próprios. Este regime ainda não está implementado no módulo; a emissão foi bloqueada por segurança.',
            default => "O regime de IVA '{$regime}' não é reconhecido. A emissão fiscal foi bloqueada por segurança.",
        };

        throw new \DomainException($mensagem);
    }

    public static function taxaPadrao(int $empresaId): ?string
    {
        $fiscal = self::obter($empresaId);

        // 7% do Regime Simplificado não é uma taxa de IVA por linha.
        // Exclusão também não pode usar a taxa geral como fallback.
        if (strtolower(trim((string) $fiscal['regime_iva'])) !== 'geral') {
            return null;
        }

        $taxa = (float) $fiscal['taxa_iva_padrao'];
        $permitidas = array_map('floatval', (array) config('faturacao.taxas_iva_permitidas', []));

        return collect($permitidas)->contains(fn (float $permitida) => abs($permitida - $taxa) < 0.0001)
            ? number_format($taxa, 2, '.', '')
            : number_format((float) config('faturacao.taxa_iva_geral'), 2, '.', '');
    }

    /** @return array<string, array<string, mixed>> */
    public static function motivosDisponiveis(int $empresaId): array
    {
        $ativos = self::obter($empresaId)['motivos_isencao_ativos'];
        $catalogo = (array) config('faturacao.motivos_isencao', []);

        return array_filter(
            $catalogo,
            fn (array $motivo, string $codigo) => in_array($codigo, $ativos, true)
                && in_array($motivo['tipo'] ?? null, ['ISE', 'NS'], true),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
