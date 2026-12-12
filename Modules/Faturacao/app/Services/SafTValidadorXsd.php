<?php

namespace Modules\Faturacao\Services;

use DOMDocument;

/**
 * Valida o XML do SAF-T (AO) contra o XSD oficial.
 *
 * "XML bem formado" não é "XML conforme ao XSD", e nenhum dos dois é "aceite
 * pela AGT": esta classe cobre só o segundo passo, e só quando o XSD oficial
 * estiver presente em `faturacao.saft_xsd_path`.
 */
class SafTValidadorXsd
{
    public function caminhoXsd(): string
    {
        return (string) config('faturacao.saft_xsd_path');
    }

    public function disponivel(): bool
    {
        $caminho = $this->caminhoXsd();

        return $caminho !== '' && is_file($caminho);
    }

    /**
     * SHA-256 do ficheiro efectivamente carregado. A existência do caminho
     * não prova que o esquema seja a referência técnica adoptada.
     */
    public function sha256(): ?string
    {
        if (! $this->disponivel()) {
            return null;
        }

        $hash = hash_file('sha256', $this->caminhoXsd());

        return is_string($hash) ? strtolower($hash) : null;
    }

    /** Confirma a identidade exacta do XSD 1.01_01 fixado pelo projecto. */
    public function referenciaAdotadaVerificada(): bool
    {
        $hash = $this->sha256();

        return $hash !== null
            && hash_equals(
                'c0d3410861cf2256a4088f05f92ba75dc616019af0ed69825c164bc15c7bb952',
                $hash,
            );
    }

    /**
     * targetNamespace declarado no XSD oficial (null se não houver XSD ou namespace).
     * O exportador usa-o como xmlns do ficheiro, em vez de se adivinhar um valor.
     */
    public function namespaceAlvo(): ?string
    {
        if (! $this->disponivel()) {
            return null;
        }

        $anterior = libxml_use_internal_errors(true);

        try {
            $doc = new DOMDocument;

            if (! $doc->load($this->caminhoXsd()) || $doc->documentElement === null) {
                return null;
            }

            $namespace = trim($doc->documentElement->getAttribute('targetNamespace'));

            return $namespace !== '' ? $namespace : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($anterior);
        }
    }

    /**
     * @return list<string> erros de validação; vazio quando o XML é conforme ao XSD
     *
     * @throws \RuntimeException se o XSD oficial não estiver disponível
     */
    public function validar(string $xml): array
    {
        if (! $this->disponivel()) {
            throw new \RuntimeException('XSD oficial do SAF-T (AO) não encontrado em "'.$this->caminhoXsd().'".');
        }

        $anterior = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $doc = new DOMDocument;

            if (! $doc->loadXML($xml)) {
                return $this->erros('XML mal formado');
            }

            if ($doc->schemaValidate($this->caminhoXsd())) {
                return [];
            }

            return $this->erros('Validação XSD falhou');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($anterior);
        }
    }

    /** @return list<string> */
    protected function erros(string $mensagemPorOmissao): array
    {
        $erros = [];

        foreach (libxml_get_errors() as $erro) {
            $erros[] = trim($erro->message).' (linha '.$erro->line.')';
        }

        return $erros !== [] ? array_slice($erros, 0, 50) : [$mensagemPorOmissao.'.'];
    }
}
