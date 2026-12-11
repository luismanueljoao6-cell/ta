<?php

namespace Modules\Faturacao\Services;

use DOMDocument;
use DOMElement;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\NotaCreditoDebito;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Support\Dinheiro;
use Modules\Faturacao\Support\PayloadAssinaturaAgt;

/**
 * ESTRUTURA PROVISÓRIA do SAF-T (AO): ainda NÃO validada contra o XSD oficial
 * da AGT (falta, por exemplo, a confirmação do namespace e da estrutura de Payments (recibos)). Tem
 * TaxTable e DocumentTotals, mas só deixa de ser provisória quando o XSD oficial
 * (faturacao.saft_xsd_path) a aceitar — o GerarSafTJob valida com o SafTValidadorXsd e
 * só publica o que passou. Não submeter à AGT sem validação XSD e software
 * certificado — ver README.
 *
 * Todas as queries filtram explicitamente por empresa_id e ignoram a
 * TenantScope, por isso não dependem de tenant ambiente (jobs/comandos).
 */
class SafTExportService
{
    public function gerar(Empresa $empresa, Carbon $inicio, Carbon $fim): string
    {
        if ($this->exportacaoBloqueada()) {
            throw new \RuntimeException('Exportação SAF-T bloqueada em produção: sem número de validação do software atribuído pela AGT.');
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;

        $doc->appendChild($doc->createComment(' ESTRUTURA PROVISÓRIA: não validada contra o XSD oficial da AGT. Não submeter sem validação e certificação. '));

        $raiz = $doc->createElement('AuditFile');
        $doc->appendChild($raiz);

        // Os dados mestre são reconstruídos exclusivamente dos snapshots fiscais imutáveis.
        $impostosUsados = [];
        $dadosMestres = ['clientes' => [], 'produtos' => [], 'emitente' => null];
        $fonte = $this->documentosFonte($doc, $empresa, $inicio, $fim, $impostosUsados, $dadosMestres);

        $raiz->appendChild($this->cabecalho($doc, $empresa, $inicio, $fim, $dadosMestres['emitente']));
        $raiz->appendChild($this->tabelasMestras($doc, $dadosMestres['clientes'], $dadosMestres['produtos'], $impostosUsados));
        $raiz->appendChild($fonte);

        $xml = (string) $doc->saveXML();
        $namespace = $this->namespaceDoFicheiro();

        if ($namespace !== null) {
            $xml = preg_replace(
                '/<AuditFile>/',
                '<AuditFile xmlns="'.htmlspecialchars($namespace, ENT_XML1 | ENT_QUOTES, 'UTF-8').'">',
                $xml,
                1
            ) ?? $xml;
        }

        return $xml;
    }

    /** xmlns do ficheiro: o configurado ou, se houver XSD oficial, o seu targetNamespace. Null = sem namespace. */
    protected function namespaceDoFicheiro(): ?string
    {
        $configurado = trim((string) config('faturacao.saft_namespace', ''));
        $namespace = $configurado !== '' ? $configurado : app(SafTValidadorXsd::class)->namespaceAlvo();

        if ($namespace === null || $namespace === '') {
            return null;
        }

        if (! preg_match('/^[A-Za-z0-9:._\-\/]+$/', $namespace)) {
            throw new \RuntimeException('O namespace do SAF-T (AO) contém caracteres inválidos.');
        }

        return $namespace;
    }

    /** Em produção, o SAF-T fica bloqueado sem o número de validação atribuído ao software pela AGT. */
    public function exportacaoBloqueada(): bool
    {
        $numeroValidacao = trim((string) config('faturacao.saft_software_validation_number', ''));

        return app()->isProduction() && ($numeroValidacao === '' || $numeroValidacao === '0');
    }

    /** Devolve a mensagem de erro do período, ou null se for válido. */
    public function validarPeriodo(Carbon $inicio, Carbon $fim): ?string
    {
        if ($fim->lt($inicio)) {
            return 'A data de fim não pode ser anterior à data de início.';
        }

        // O cabeçalho (FiscalYear) assenta no ano de início: um período a
        // cavalo de dois anos fiscais daria um ficheiro inconsistente.
        if ($inicio->year !== $fim->year) {
            return 'O período tem de estar contido no mesmo ano fiscal.';
        }

        return null;
    }

    /** Texto seguro: escapa automaticamente e remove caracteres inválidos em XML. */
    protected function no(DOMDocument $doc, string $nome, string|int|float|null $valor): DOMElement
    {
        $limpo = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', (string) $valor) ?? '';

        $no = $doc->createElement($nome);
        $no->appendChild($doc->createTextNode($limpo));

        return $no;
    }

    protected function cabecalho(DOMDocument $doc, Empresa $empresa, Carbon $inicio, Carbon $fim, ?array $emitenteSnapshot = null): DOMElement
    {
        $emitente = $emitenteSnapshot ?? [
            'numero_registo_comercial' => $empresa->numero_registo_comercial,
            'nif' => $empresa->nif,
            'nome_legal' => $empresa->nome_legal,
            'nome_comercial' => $empresa->nome_comercial,
            'morada' => $empresa->morada,
            'municipio' => $empresa->municipio,
            'provincia' => $empresa->provincia,
            'telefone' => $empresa->telefone,
            'email' => $empresa->email,
            'tax_entity' => data_get($empresa->configuracoes, 'faturacao.saft_tax_entity'),
        ];
        $registoComercial = trim((string) ($emitente['numero_registo_comercial'] ?? ''));
        $nif = trim((string) ($emitente['nif'] ?? ''));
        $nome = trim((string) (($emitente['nome_legal'] ?? null) ?: ($emitente['nome_comercial'] ?? '')));
        $morada = trim((string) ($emitente['morada'] ?? ''));
        $municipio = trim((string) ($emitente['municipio'] ?? ''));

        $identificadores = [
            'numero_registo_comercial' => $registoComercial,
            'NIF' => $nif,
            'nome_legal/nome_comercial' => $nome,
            'morada' => $morada,
            'municipio' => $municipio,
            'TaxEntity' => trim((string) ($emitente['tax_entity'] ?? '')),
            'faturacao.saft_product_company_tax_id' => trim((string) config('faturacao.saft_product_company_tax_id')),
            'faturacao.saft_software_validation_number' => trim((string) config('faturacao.saft_software_validation_number')),
        ];

        if (! preg_match('~^[^/]+/[^/]+$~', trim((string) config('faturacao.saft_product_id', '')))) {
            throw new \RuntimeException('Cabeçalho SAF-T: ProductID deve seguir o formato Nome da aplicação/Nome da empresa produtora.');
        }

        foreach ($identificadores as $campo => $valor) {
            if ($valor === '') {
                throw new \RuntimeException("Cabeçalho SAF-T: falta preencher {$campo}; exportação interrompida.");
            }
        }

        $limites = [
            'CompanyID' => [50, $registoComercial],
            'TaxRegistrationNumber' => [20, $nif],
            'CompanyName' => [200, $nome],
            'AddressDetail' => [200, $morada],
            'City' => [50, $municipio],
            'Province' => [50, (string) ($emitente['provincia'] ?? '')],
            'TaxEntity' => [20, trim((string) ($emitente['tax_entity'] ?? ''))],
            'ProductCompanyTaxID' => [20, trim((string) config('faturacao.saft_product_company_tax_id'))],
            'ProductID' => [255, trim((string) config('faturacao.saft_product_id', ''))],
            'ProductVersion' => [30, (string) config('faturacao.agt.software.product_version', '1.0.0')],
        ];
        foreach ($limites as $campo => [$limite, $valor]) {
            if (mb_strlen($valor) > $limite) {
                throw new \RuntimeException("Cabeçalho SAF-T: {$campo} excede o limite de {$limite} caracteres do XSD.");
            }
        }
        if (! preg_match('/^[0-9]{10,15}$/', $nif)) {
            throw new \RuntimeException('Cabeçalho SAF-T: TaxRegistrationNumber tem de ser NIF angolano sem espaços, com 10 a 15 algarismos.');
        }
        if (! preg_match('~^(?:[0-9]+/AGT/[0-9]{4}|0)$~', trim((string) config('faturacao.saft_software_validation_number')))) {
            throw new \RuntimeException('Cabeçalho SAF-T: SoftwareValidationNumber não respeita o padrão NNN/AGT/AAAA ou 0 do XSD.');
        }

        $cab = $doc->createElement('Header');
        $camposIniciais = [
            'AuditFileVersion' => '1.01_01',
            'CompanyID' => $registoComercial,
            'TaxRegistrationNumber' => $nif,
            'TaxAccountingBasis' => 'F',
            'CompanyName' => $nome,
        ];

        foreach ($camposIniciais as $nomeCampo => $valor) {
            $cab->appendChild($this->no($doc, $nomeCampo, $valor));
        }

        if (trim((string) ($emitente['nome_comercial'] ?? '')) !== '' && mb_strlen((string) $emitente['nome_comercial']) > 60) {
            throw new \RuntimeException('Cabeçalho SAF-T: BusinessName excede o limite de 60 caracteres do XSD.');
        }
        if (trim((string) ($emitente['nome_comercial'] ?? '')) !== '' && ($emitente['nome_comercial'] ?? null) !== $nome) {
            $cab->appendChild($this->no($doc, 'BusinessName', $emitente['nome_comercial']));
        }

        $moradaEmpresa = $doc->createElement('CompanyAddress');
        $moradaEmpresa->appendChild($this->no($doc, 'AddressDetail', $morada));
        $moradaEmpresa->appendChild($this->no($doc, 'City', $municipio));
        if (trim((string) ($emitente['provincia'] ?? '')) !== '') {
            $moradaEmpresa->appendChild($this->no($doc, 'Province', $emitente['provincia']));
        }
        $moradaEmpresa->appendChild($this->no($doc, 'Country', 'AO'));
        $cab->appendChild($moradaEmpresa);

        $camposFinais = [
            'FiscalYear' => $inicio->year,
            'StartDate' => $inicio->format('Y-m-d'),
            'EndDate' => $fim->format('Y-m-d'),
            'CurrencyCode' => 'AOA',
            'DateCreated' => now()->format('Y-m-d'),
            'TaxEntity' => $emitente['tax_entity'],
            'ProductCompanyTaxID' => config('faturacao.saft_product_company_tax_id'),
            'SoftwareValidationNumber' => config('faturacao.saft_software_validation_number'),
            'ProductID' => trim((string) config('faturacao.saft_product_id', '')),
            'ProductVersion' => (string) config('faturacao.agt.software.product_version', '1.0.0'),
        ];

        foreach ($camposFinais as $nomeCampo => $valor) {
            $cab->appendChild($this->no($doc, $nomeCampo, $valor));
        }

        if (trim((string) ($emitente['telefone'] ?? '')) !== '') {
            $cab->appendChild($this->no($doc, 'Telephone', $emitente['telefone']));
        }
        if (trim((string) ($emitente['email'] ?? '')) !== '') {
            $cab->appendChild($this->no($doc, 'Email', $emitente['email']));
        }

        return $cab;
    }

    /**
     * @param  array<string, array<string, mixed>>  $clientes
     * @param  array<string, array<string, mixed>>  $produtos
     * @param  array<string, array{0: string, 1: string, 2: string, 3: string}>  $impostosUsados
     */
    protected function tabelasMestras(DOMDocument $doc, array $clientes, array $produtos, array $impostosUsados = []): DOMElement
    {
        $tabelas = $doc->createElement('MasterFiles');

        ksort($clientes);
        foreach ($clientes as $customerId => $cliente) {
            $c = $doc->createElement('Customer');
            $c->appendChild($this->no($doc, 'CustomerID', $customerId));
            $c->appendChild($this->no($doc, 'AccountID', $cliente['account_id']));
            $c->appendChild($this->no($doc, 'CustomerTaxID', $cliente['tax_id']));
            $c->appendChild($this->no($doc, 'CompanyName', $cliente['nome']));

            $morada = $doc->createElement('BillingAddress');
            $morada->appendChild($this->no($doc, 'AddressDetail', $cliente['morada_detalhe']));
            $morada->appendChild($this->no($doc, 'City', $cliente['cidade']));
            if ($cliente['codigo_postal'] !== '') {
                $morada->appendChild($this->no($doc, 'PostalCode', $cliente['codigo_postal']));
            }
            if ($cliente['provincia'] !== '') {
                $morada->appendChild($this->no($doc, 'Province', $cliente['provincia']));
            }
            $morada->appendChild($this->no($doc, 'Country', $cliente['pais']));
            $c->appendChild($morada);

            if ($cliente['telefone'] !== '') {
                $c->appendChild($this->no($doc, 'Telephone', $cliente['telefone']));
            }
            if ($cliente['email'] !== '') {
                $c->appendChild($this->no($doc, 'Email', $cliente['email']));
            }
            $c->appendChild($this->no($doc, 'SelfBillingIndicator', $cliente['autofaturacao']));
            $tabelas->appendChild($c);
        }

        ksort($produtos);
        foreach ($produtos as $productCode => $produto) {
            $p = $doc->createElement('Product');
            $p->appendChild($this->no($doc, 'ProductType', $produto['tipo']));
            $p->appendChild($this->no($doc, 'ProductCode', $productCode));
            $p->appendChild($this->no($doc, 'ProductDescription', $produto['descricao']));
            $p->appendChild($this->no($doc, 'ProductNumberCode', $produto['numero_codigo']));
            $tabelas->appendChild($p);
        }

        $tabelas->appendChild($this->tabelaDeImpostos($doc, $impostosUsados));

        return $tabelas;
    }

    /**
     * Reúne MasterFiles apenas a partir dos dados históricos congelados no documento.
     * Uma colisão de identificador com conteúdo diferente bloqueia a exportação.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array{clientes: array<string, array<string, mixed>>, produtos: array<string, array<string, mixed>>, emitente: ?array<string, mixed>}  $dadosMestres
     */
    protected function acumularDadosMestres(array $snapshot, array &$dadosMestres): void
    {
        $emitente = $snapshot['emitente'] ?? null;
        $adquirente = $snapshot['adquirente'] ?? null;
        $identificadores = $snapshot['identificadores_saft'] ?? [];
        $customerId = $identificadores['customer_id'] ?? null;

        if (! is_array($emitente) || ! is_array($adquirente)
            || ! is_string($customerId) || ! preg_match('/^C[a-f0-9]{29}$/', $customerId)) {
            throw new \RuntimeException('Snapshot fiscal sem emitente, adquirente ou CustomerID histórico válido; exportação interrompida.');
        }

        if ($dadosMestres['emitente'] === null) {
            $dadosMestres['emitente'] = $emitente;
        } elseif ($dadosMestres['emitente'] !== $emitente) {
            throw new \RuntimeException('O período contém snapshots com dados diferentes do emitente; separar períodos ou regularizar a origem histórica antes de exportar.');
        }

        $pais = strtoupper(trim((string) ($adquirente['pais'] ?? '')));
        $pais = $pais === 'ANGOLA' ? 'AO' : $pais;
        $nifCliente = trim((string) ($adquirente['nif'] ?? ''));

        if ($nifCliente === '' && $pais !== 'AO') {
            throw new \RuntimeException("Snapshot do cliente {$customerId}: comprador estrangeiro sem identificação fiscal; o NIF genérico 999999999 só se aplica a compradores domésticos sem identificação.");
        }

        $moradaDetalhe = trim((string) ($adquirente['morada_detalhe'] ?? ''));
        $cidade = trim((string) ($adquirente['morada_cidade'] ?? ''));
        $autofaturacao = $adquirente['saft_self_billing_indicator'] ?? null;

        if ($moradaDetalhe === '' || $cidade === '' || ! preg_match('/^[A-Z]{2}$/', $pais)) {
            throw new \RuntimeException("Snapshot do cliente {$customerId}: morada SAF-T estruturada ou país ISO em falta.");
        }
        if (! in_array($autofaturacao, [0, 1, false, true, '0', '1'], true)) {
            throw new \RuntimeException("Snapshot do cliente {$customerId}: indicador de autofaturação sem valor explícito.");
        }
        if ((int) $autofaturacao === 1) {
            throw new \RuntimeException("Snapshot do cliente {$customerId}: autofaturação ainda não está suportada no fluxo fiscal; exportação interrompida.");
        }

        $cliente = [
            'account_id' => trim((string) ($adquirente['saft_account_id'] ?? '')) ?: 'Desconhecido',
            'tax_id' => $nifCliente !== '' ? $nifCliente : PayloadAssinaturaAgt::NIF_CONSUMIDOR_FINAL,
            'nome' => trim((string) ($adquirente['nome'] ?? '')),
            'morada_detalhe' => $moradaDetalhe,
            'cidade' => $cidade,
            'codigo_postal' => trim((string) ($adquirente['morada_codigo_postal'] ?? '')),
            'provincia' => trim((string) ($adquirente['morada_provincia'] ?? '')),
            'pais' => $pais,
            'telefone' => trim((string) ($adquirente['telefone'] ?? '')),
            'email' => trim((string) ($adquirente['email'] ?? '')),
            'autofaturacao' => (int) $autofaturacao,
        ];

        $comprimentosCliente = [
            'nome' => [200, $cliente['nome']],
            'morada_detalhe' => [200, $cliente['morada_detalhe']],
            'cidade' => [50, $cliente['cidade']],
            'codigo_postal' => [20, $cliente['codigo_postal']],
            'provincia' => [50, $cliente['provincia']],
            'telefone' => [20, $cliente['telefone']],
            'email' => [60, $cliente['email']],
            'tax_id' => [20, $cliente['tax_id']],
            'account_id' => [30, $cliente['account_id']],
        ];
        if ($cliente['nome'] === '' || $cliente['morada_detalhe'] === '' || $cliente['cidade'] === '') {
            throw new \RuntimeException("Snapshot do cliente {$customerId}: nome e morada estruturada são obrigatórios.");
        }
        foreach ($comprimentosCliente as $campo => [$limite, $valor]) {
            if (mb_strlen($valor) > $limite) {
                throw new \RuntimeException("Snapshot do cliente {$customerId}: campo {$campo} excede o limite XSD ({$limite}).");
            }
        }
        if (! preg_match('~^(?:[0-9A-Za-z/._+*-]*|Desconhecido)$~', $cliente['account_id'])) {
            throw new \RuntimeException("Snapshot do cliente {$customerId}: AccountID não respeita o padrão XSD.");
        }
        if (isset($dadosMestres['clientes'][$customerId])
            && $dadosMestres['clientes'][$customerId] !== $cliente) {
            throw new \RuntimeException("Colisão do CustomerID histórico {$customerId}: os snapshots não representam o mesmo cliente.");
        }
        $dadosMestres['clientes'][$customerId] = $cliente;

        foreach ((array) ($snapshot['linhas'] ?? []) as $linha) {
            $produto = $linha['produto'] ?? null;
            $productCode = is_array($produto) ? ($produto['identificadores_saft']['product_code'] ?? null) : null;
            if (! is_array($produto) || ! is_string($productCode) || ! preg_match('/^P[a-f0-9]{59}$/', $productCode)) {
                throw new \RuntimeException('Linha sem produto persistido ou sem ProductCode histórico; o XSD exige identificação de produto e não será criado um produto fictício.');
            }

            $tipo = strtoupper(trim((string) ($produto['saft_product_type'] ?? '')));
            $numeroCodigo = trim((string) ($produto['saft_product_number_code'] ?? ''));
            $descricao = trim((string) ($produto['descricao'] ?? ''));
            if (! in_array($tipo, ['P', 'S', 'O', 'E', 'I'], true) || $numeroCodigo === '' || $descricao === '') {
                throw new \RuntimeException("Snapshot do produto {$productCode}: ProductType, ProductDescription ou ProductNumberCode em falta.");
            }
            if (mb_strlen($descricao) > 200 || mb_strlen($numeroCodigo) > 60) {
                throw new \RuntimeException("Snapshot do produto {$productCode}: descrição ou ProductNumberCode excede o limite XSD.");
            }
            $unidade = trim((string) ($produto['unidade'] ?? ''));
            if ($unidade === '' || mb_strlen($unidade) > 20) {
                throw new \RuntimeException("Snapshot do produto {$productCode}: UnitOfMeasure ausente ou acima de 20 caracteres.");
            }

            $produtoMestre = ['tipo' => $tipo, 'descricao' => $descricao, 'numero_codigo' => $numeroCodigo];
            if (isset($dadosMestres['produtos'][$productCode])
                && $dadosMestres['produtos'][$productCode] !== $produtoMestre) {
                throw new \RuntimeException("Colisão do ProductCode histórico {$productCode}: os snapshots não representam o mesmo produto.");
            }
            $dadosMestres['produtos'][$productCode] = $produtoMestre;
        }
    }

    /** @param  array<string, array{0: string, 1: string, 2: string, 3: string}>  $impostosUsados  [tipo, código, taxa] por chave */
    protected function tabelaDeImpostos(DOMDocument $doc, array $impostosUsados): DOMElement
    {
        $tabela = $doc->createElement('TaxTable');

        ksort($impostosUsados);

        foreach ($impostosUsados as [$tipo, $codigo, $taxa, $descricao]) {
            $entrada = $doc->createElement('TaxTableEntry');
            $entrada->appendChild($this->no($doc, 'TaxType', $tipo));
            $entrada->appendChild($this->no($doc, 'TaxCountryRegion', 'AO'));
            $entrada->appendChild($this->no($doc, 'TaxCode', $codigo));
            $entrada->appendChild($this->no($doc, 'Description', $descricao));
            $entrada->appendChild($this->no($doc, 'TaxPercentage', $taxa));
            $tabela->appendChild($entrada);
        }

        return $tabela;
    }

    /** @param  array<string, array{0: string, 1: string, 2: string, 3: string}>  $impostosUsados */
    protected function documentosFonte(DOMDocument $doc, Empresa $empresa, Carbon $inicio, Carbon $fim, array &$impostosUsados, array &$dadosMestres): DOMElement
    {
        $fonte = $doc->createElement('SourceDocuments');
        $vendas = $doc->createElement('SalesInvoices');

        $noEntradas = $this->no($doc, 'NumberOfEntries', 0);
        $noDebito = $this->no($doc, 'TotalDebit', '0.00');
        $noCredito = $this->no($doc, 'TotalCredit', '0.00');
        $vendas->appendChild($noEntradas);
        $vendas->appendChild($noDebito);
        $vendas->appendChild($noCredito);

        $entradas = 0;
        $totalDebito = 0;   // linhas de NC (DebitAmount, valores líquidos)
        $totalCredito = 0;  // linhas de FT/ND (CreditAmount, valores líquidos)

        $de = $inicio->toDateString();
        $ate = $fim->toDateString();

        $faturas = Fatura::withoutGlobalScopes()
            ->where('empresa_id', $empresa->id)->where('estado', 'emitida')
            ->whereDate('data_emissao', '>=', $de)->whereDate('data_emissao', '<=', $ate)
            ->with('linhas')->orderBy('serie_id')->orderBy('numero_sequencial')->lazy(200);

        foreach ($faturas as $f) {
            $snapshot = is_array($f->snapshot_fiscal) ? $f->snapshot_fiscal : [];
            $this->acumularDadosMestres($snapshot, $dadosMestres);
            $vendas->appendChild($this->documento($doc, $f->tipoDocumentoFiscal(), $f, 'CreditAmount', $impostosUsados, $snapshot));
            $totalCredito += Dinheiro::centimos($f->valor_sem_iva);
            $entradas++;
        }

        $notas = NotaCreditoDebito::withoutGlobalScopes()
            ->where('empresa_id', $empresa->id)->where('estado', 'emitida')
            ->whereDate('data_emissao', '>=', $de)->whereDate('data_emissao', '<=', $ate)
            ->with('linhas')->orderBy('serie_id')->orderBy('numero_sequencial')->lazy(200);

        foreach ($notas as $n) {
            $snapshot = is_array($n->snapshot_fiscal) ? $n->snapshot_fiscal : [];
            $this->acumularDadosMestres($snapshot, $dadosMestres);
            $ehCredito = $n->tipo === 'credito';
            $vendas->appendChild($this->documento($doc, $n->tipoDocumentoFiscal(), $n, $ehCredito ? 'DebitAmount' : 'CreditAmount', $impostosUsados, $snapshot));
            $ehCredito
                ? $totalDebito += Dinheiro::centimos($n->valor_sem_iva)
                : $totalCredito += Dinheiro::centimos($n->valor_sem_iva);
            $entradas++;
        }

        $noEntradas->textContent = (string) $entradas;
        $noDebito->textContent = Dinheiro::formatar($totalDebito);
        $noCredito->textContent = Dinheiro::formatar($totalCredito);

        $fonte->appendChild($vendas);
        $pagamentos = $this->pagamentos($doc, $empresa, $inicio, $fim);
        if ($pagamentos !== null) {
            $fonte->appendChild($pagamentos);
        }

        return $fonte;
    }

    /**
     * Serializa factura/nota exclusivamente com dados históricos congelados.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, array{0: string, 1: string, 2: string, 3: string}>  $impostosUsados
     */
    protected function documento(DOMDocument $doc, string $tipo, Fatura|NotaCreditoDebito $m, string $campoValor, array &$impostosUsados, array $snapshot): DOMElement
    {
        if ($tipo === 'FA') {
            throw new \RuntimeException("A fatura de adiantamento {$m->numero_documento} não tem mapeamento confirmado no InvoiceType do XSD 1.01_01; exportação interrompida.");
        }

        if (! preg_match('/^[^ ]+ [^\/^ ]+\/[0-9]+$/', (string) $m->numero_documento)) {
            throw new \RuntimeException("O número {$m->numero_documento} não respeita o formato InvoiceNo/PaymentRefNo do XSD SAF-T AO.");
        }

        $identificadores = $snapshot['identificadores_saft'] ?? [];
        $customerId = $identificadores['customer_id'] ?? null;
        $configuracao = $snapshot['configuracao_fiscal'] ?? [];
        $regimes = $configuracao['regimes_especiais'] ?? [];
        $sourceId = trim((string) ($configuracao['source_id'] ?? ''));
        $sourceBilling = strtoupper(trim((string) ($configuracao['source_billing'] ?? '')));

        if (! is_string($customerId) || ! preg_match('/^C[a-f0-9]{29}$/', $customerId)) {
            throw new \RuntimeException("Documento {$m->numero_documento}: CustomerID histórico ausente ou inválido.");
        }
        if ($sourceId === '' || strlen($sourceId) > 30 || ! in_array($sourceBilling, ['P', 'I', 'M'], true)) {
            throw new \RuntimeException("Documento {$m->numero_documento}: SourceID/SourceBilling sem origem válida congelada.");
        }
        foreach (['autofaturacao', 'iva_caixa', 'faturacao_terceiros', 'retencao_iva_terceiros'] as $indicador) {
            if (! array_key_exists($indicador, $regimes) || ! in_array($regimes[$indicador], [0, 1, false, true, '0', '1'], true)) {
                throw new \RuntimeException("Documento {$m->numero_documento}: regime especial {$indicador} não foi declarado explicitamente.");
            }
        }
        if ((int) $regimes['autofaturacao'] === 1
            || (int) $regimes['iva_caixa'] === 1
            || (int) $regimes['faturacao_terceiros'] === 1
            || (int) $regimes['retencao_iva_terceiros'] === 1) {
            throw new \RuntimeException("Documento {$m->numero_documento}: o regime especial declarado ainda não tem tratamento fiscal completo no exportador SAF-T.");
        }
        if (! $m->data_hora_sistema || ! $m->data_emissao || trim((string) $m->hash) === '' || $m->chave_versao === null) {
            throw new \RuntimeException("Documento {$m->numero_documento}: data de sistema, hash ou controlo de hash em falta.");
        }

        // O campo Hash do SAF-T AO 1.01 é a assinatura fiscal legada (máximo 172
        // caracteres). A coluna hash contém actualmente o JWS RS256 da API de
        // Facturação Electrónica; não são formatos intercambiáveis. Nunca truncar
        // nem serializar o JWS como Hash SAF-T.
        if (mb_strlen(trim((string) $m->hash)) > 172) {
            throw new \RuntimeException("Documento {$m->numero_documento}: a assinatura JWS da Facturação Electrónica não é compatível com o campo Hash do SAF-T AO 1.01 (máximo 172 caracteres); não é convertida nem truncada. Exportação interrompida.");
        }

        $no = $doc->createElement('Invoice');
        $no->appendChild($this->no($doc, 'InvoiceNo', $m->numero_documento));

        $estado = $doc->createElement('DocumentStatus');
        $estado->appendChild($this->no($doc, 'InvoiceStatus', 'N'));
        $estado->appendChild($this->no($doc, 'InvoiceStatusDate', $m->data_hora_sistema->format('Y-m-d\TH:i:s')));
        $estado->appendChild($this->no($doc, 'SourceID', $sourceId));
        $estado->appendChild($this->no($doc, 'SourceBilling', $sourceBilling));
        $no->appendChild($estado);

        $no->appendChild($this->no($doc, 'Hash', $m->hash));
        $no->appendChild($this->no($doc, 'HashControl', $m->chave_versao));
        $no->appendChild($this->no($doc, 'InvoiceDate', $m->data_emissao->format('Y-m-d')));
        $no->appendChild($this->no($doc, 'InvoiceType', $tipo));

        $regimesEspeciais = $doc->createElement('SpecialRegimes');
        $regimesEspeciais->appendChild($this->no($doc, 'SelfBillingIndicator', (int) $regimes['autofaturacao']));
        $regimesEspeciais->appendChild($this->no($doc, 'CashVATSchemeIndicator', (int) $regimes['iva_caixa']));
        $indicadorTerceiros = ((int) $regimes['faturacao_terceiros']) + (2 * (int) $regimes['retencao_iva_terceiros']);
        $regimesEspeciais->appendChild($this->no($doc, 'ThirdPartiesBillingIndicator', $indicadorTerceiros));
        $no->appendChild($regimesEspeciais);

        $no->appendChild($this->no($doc, 'SourceID', $sourceId));
        $no->appendChild($this->no($doc, 'SystemEntryDate', $m->data_hora_sistema->format('Y-m-d\TH:i:s')));
        $no->appendChild($this->no($doc, 'CustomerID', $customerId));

        $linhasSnapshot = (array) ($snapshot['linhas'] ?? []);
        if ($linhasSnapshot === []) {
            throw new \RuntimeException("Documento {$m->numero_documento}: snapshot sem linhas fiscais.");
        }

        foreach (array_values($linhasSnapshot) as $indice => $linhaSnapshot) {
            $produto = $linhaSnapshot['produto'] ?? [];
            $productCode = $produto['identificadores_saft']['product_code'] ?? null;
            $productDescription = trim((string) ($produto['descricao'] ?? ''));
            $unit = trim((string) ($produto['unidade'] ?? ''));
            $taxPointDate = trim((string) ($linhaSnapshot['tax_point_date'] ?? ''));
            $descricao = trim((string) ($linhaSnapshot['descricao'] ?? ''));

            if (! is_string($productCode) || ! preg_match('/^P[a-f0-9]{59}$/', $productCode)
                || $productDescription === '' || $unit === '' || $taxPointDate === '' || $descricao === '') {
                throw new \RuntimeException("Documento {$m->numero_documento}, linha ".($indice + 1).': ProductCode, descrição/unidade ou TaxPointDate histórica em falta.');
            }
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $taxPointDate)) {
                throw new \RuntimeException("Documento {$m->numero_documento}, linha ".($indice + 1).': TaxPointDate não é uma data ISO válida.');
            }

            $motivoSnapshot = $linhaSnapshot['motivo_isencao']['codigo'] ?? null;
            $linhaFiscal = (object) [
                'taxa_iva' => $linhaSnapshot['taxa_iva'] ?? null,
                'motivo_isencao' => $motivoSnapshot,
            ];
            [$tipoImposto, $codigoImposto, $motivo] = $this->classificarImposto($m, $linhaFiscal, $configuracao);
            $taxa = number_format((float) $linhaSnapshot['taxa_iva'], 2, '.', '');
            $descricoesImposto = (array) ($configuracao['descricoes_taxa'] ?? []);
            $descricaoImposto = trim((string) ($descricoesImposto[$codigoImposto] ?? ''));
            if ($descricaoImposto === '') {
                throw new \RuntimeException("Documento {$m->numero_documento}: descrição da taxa {$codigoImposto} ausente no snapshot.");
            }
            $chaveImposto = "{$tipoImposto}|{$codigoImposto}|{$taxa}";
            $entradaImposto = [$tipoImposto, $codigoImposto, $taxa, $descricaoImposto];
            if (isset($impostosUsados[$chaveImposto]) && $impostosUsados[$chaveImposto] !== $entradaImposto) {
                throw new \RuntimeException("Documento {$m->numero_documento}: mapeamento histórico da taxa {$codigoImposto} diverge dentro do período.");
            }
            $impostosUsados[$chaveImposto] = $entradaImposto;

            $l = $doc->createElement('Line');
            $l->appendChild($this->no($doc, 'LineNumber', $indice + 1));
            $l->appendChild($this->no($doc, 'ProductCode', $productCode));
            $l->appendChild($this->no($doc, 'ProductDescription', $productDescription));
            $l->appendChild($this->no($doc, 'Quantity', $linhaSnapshot['quantidade']));
            $l->appendChild($this->no($doc, 'UnitOfMeasure', $unit));
            $l->appendChild($this->no($doc, 'UnitPrice', Dinheiro::formatar(Dinheiro::centimos($linhaSnapshot['preco_unitario']))));
            $l->appendChild($this->no($doc, 'TaxPointDate', $taxPointDate));

            if ($m instanceof NotaCreditoDebito && $m->fatura_id) {
                $faturaOrigem = Fatura::withoutGlobalScopes()
                    ->where('empresa_id', $m->empresa_id)
                    ->find($m->fatura_id);
                if (! $faturaOrigem || trim((string) $faturaOrigem->numero_documento) === '') {
                    throw new \RuntimeException("Nota {$m->numero_documento}: referência à factura original em falta.");
                }
                $motivoNota = trim((string) $m->motivo);
                if ($motivoNota === '' || mb_strlen($motivoNota) > 50) {
                    throw new \RuntimeException("Nota {$m->numero_documento}: Reason tem de ter entre 1 e 50 caracteres; não será truncado.");
                }
                $referencias = $doc->createElement('References');
                $referencias->appendChild($this->no($doc, 'Reference', $faturaOrigem->numero_documento));
                $referencias->appendChild($this->no($doc, 'Reason', $motivoNota));
                $l->appendChild($referencias);
            }

            $l->appendChild($this->no($doc, 'Description', $descricao));
            $l->appendChild($this->no($doc, $campoValor, Dinheiro::formatar(Dinheiro::centimos($linhaSnapshot['valor_sem_iva']))));

            $imposto = $doc->createElement('Tax');
            $imposto->appendChild($this->no($doc, 'TaxType', $tipoImposto));
            $imposto->appendChild($this->no($doc, 'TaxCountryRegion', 'AO'));
            $imposto->appendChild($this->no($doc, 'TaxCode', $codigoImposto));
            $imposto->appendChild($this->no($doc, 'TaxPercentage', $taxa));
            $l->appendChild($imposto);

            if ($motivo !== null) {
                $mencao = $m instanceof NotaCreditoDebito && $m->tipo === 'debito'
                    ? trim((string) ($configuracao['nd_mencao_nao_sujeicao'] ?? ''))
                    : trim((string) ($linhaSnapshot['motivo_isencao']['mencao'] ?? ''));
                if (mb_strlen($mencao) < 6 || mb_strlen($mencao) > 60 || ! preg_match('/^(M[0-9]{2})+$/', $motivo)) {
                    throw new \RuntimeException("Documento {$m->numero_documento}, linha ".($indice + 1).': TaxExemptionReason/TaxExemptionCode não respeitam os limites e padrões XSD.');
                }
                $l->appendChild($this->no($doc, 'TaxExemptionReason', $mencao));
                $l->appendChild($this->no($doc, 'TaxExemptionCode', $motivo));
            }

            $no->appendChild($l);
        }

        $totais = $doc->createElement('DocumentTotals');
        $totais->appendChild($this->no($doc, 'TaxPayable', Dinheiro::formatar(Dinheiro::centimos($m->valor_iva))));
        $totais->appendChild($this->no($doc, 'NetTotal', Dinheiro::formatar(Dinheiro::centimos($m->valor_sem_iva))));
        $totais->appendChild($this->no($doc, 'GrossTotal', Dinheiro::formatar(Dinheiro::centimos($m->valor_total))));
        $no->appendChild($totais);

        return $no;
    }

    /** Recibos permanecem bloqueados até o mapeamento completo das linhas fiscais de Payments. */
    protected function pagamentos(DOMDocument $doc, Empresa $empresa, Carbon $inicio, Carbon $fim): ?DOMElement
    {
        $existeRecibo = Recibo::withoutGlobalScopes()
            ->where('empresa_id', $empresa->id)
            ->whereIn('estado', ['emitido', 'anulado'])
            ->whereDate('data_emissao', '>=', $inicio->toDateString())
            ->whereDate('data_emissao', '<=', $fim->toDateString())
            ->exists();

        if ($existeRecibo) {
            throw new \RuntimeException('O período contém recibos, mas o mapeamento completo de Payments (DocumentStatus, linhas, origem, imposto e totais) ainda não foi fechado; exportação interrompida.');
        }

        return null;
    }

    /**
     * Mesma classificação que segue para a AGT (AgtDocumentoBuilder): IVA com código da
     * taxa, isento (IVA/ISE) ou não sujeito (NS); nota de débito é sempre não sujeita.
     *
     * @return array{0: string, 1: string, 2: ?string} [taxType, taxCode, taxExemptionCode]
     */
    public function classificarImposto(Fatura|NotaCreditoDebito $documento, object $linha, array $configuracaoFiscal = []): array
    {
        $taxa = (float) $linha->taxa_iva;

        if ($taxa > 0) {
            $codigos = (array) ($configuracaoFiscal['codigos_taxa'] ?? config('faturacao.agt.codigos_taxa', []));

            $chave = number_format($taxa, 2, '.', '');
            $codigo = $codigos[$chave] ?? null;

            if (! is_string($codigo) || trim($codigo) === '') {
                throw new \RuntimeException("A taxa de IVA {$chave}% não tem código SAF-T (AO) configurado; a exportação foi interrompida.");
            }
            if (! preg_match('/^(?:NOR|ISE|OUT|[0-9.]+|NS|NA)$/', $codigo)) {
                throw new \RuntimeException("O código {$codigo} da taxa {$chave}% não é permitido pelo XSD SAF-T AO 1.01_01.");
            }

            return ['IVA', $codigo, null];
        }

        if ($documento instanceof NotaCreditoDebito && $documento->tipo === 'debito') {
            $codigo = strtoupper(trim((string) ($configuracaoFiscal['nd_codigo_nao_sujeicao'] ?? config('faturacao.agt.nd_codigo_nao_sujeicao'))));

            if ($codigo === '') {
                throw new \RuntimeException('A nota de débito não tem código de não sujeição configurado para o SAF-T (AO).');
            }

            return ['NS', 'NS', $codigo];
        }

        $motivo = strtoupper(trim((string) ($linha->motivo_isencao ?? '')));
        $motivos = (array) ($configuracaoFiscal['motivos_isencao'] ?? config('faturacao.motivos_isencao', []));
        $entrada = $motivos[$motivo] ?? null;

        if ($motivo === '' || ! is_array($entrada)) {
            throw new \RuntimeException('Uma linha isenta não tem um motivo de isenção SAF-T (AO) válido.');
        }

        $tipo = $entrada['tipo'] ?? null;

        if ($tipo === 'NS') {
            return ['NS', 'NS', $motivo];
        }

        if ($tipo !== 'ISE') {
            throw new \RuntimeException("O código {$motivo} não é um motivo de isenção aplicável a uma linha SAF-T (AO).");
        }

        return ['IVA', 'ISE', $motivo];
    }
}
