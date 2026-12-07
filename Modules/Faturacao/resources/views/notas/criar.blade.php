@extends('core::layouts.app')

@section('titulo', $tipo === 'credito' ? 'Nova nota de crédito' : 'Nova nota de débito')

@section('conteudo')
    @php
        $linhasParaMostrar = $linhasIniciais !== [] ? $linhasIniciais : [[
            'produto_id' => null,
            'descricao' => '',
            'quantidade' => 1,
            'preco_unitario' => 0,
            'taxa_iva' => 0,
            'motivo_isencao' => '',
        ]];
    @endphp
    <div class="w-full max-w-3xl"
         data-faturacao-nota
         data-credito="{{ $tipo === 'credito' ? 'true' : 'false' }}"
         data-com-taxa="{{ $taxaNaInterface ? 'true' : 'false' }}">
        <h1 class="text-xl font-semibold text-slate-900">{{ $tipo === 'credito' ? 'Nova nota de crédito' : 'Nova nota de débito' }}</h1>
        <p class="mt-1 text-sm text-slate-500">
            @if ($tipo === 'credito')
                Corrige a factura {{ $fatura->numero_documento }}. Cada linha tem de indicar se é devolução de quantidade ou ajuste monetário.
            @else
                Uma nota de débito não liquida IVA. Fica como rascunho — só recebe número e assinatura fiscal quando a emitires.
            @endif
        </p>

        @if ($errors->any())
            <div class="mt-4 rounded-md bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700">
                <ul class="list-disc space-y-1 pl-4">
                    @foreach ($errors->all() as $erro)
                        <li>{{ $erro }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <template data-nota-produtos-template>
            <select class="col-span-12 rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                <option value="">Seleccionar produto/serviço</option>
                @foreach ($produtos as $produto)
                    <option value="{{ $produto->id }}">{{ $produto->nome }} — {{ $produto->codigo }}</option>
                @endforeach
            </select>
        </template>
        <form method="POST" action="{{ route('faturacao.notas.guardar') }}" class="mt-6 space-y-6" data-nota-form>
            @csrf
            <input type="hidden" name="tipo" value="{{ $tipo }}">

            @if ($fatura)
                <input type="hidden" name="fatura_id" value="{{ $fatura->id }}">
                <p class="rounded-md bg-slate-50 border border-slate-200 px-4 py-3 text-sm text-slate-600">
                    Fatura de origem: <strong>{{ $fatura->numero_documento }}</strong> — {{ $fatura->cliente_nome ?? $fatura->cliente->nome }}
                </p>
            @else
                <div>
                    <label for="cliente_id" class="block text-sm font-medium text-slate-700">Cliente</label>
                    <select name="cliente_id" id="cliente_id" required class="mt-1 block w-full rounded-md border border-slate-300 px-3 py-2 text-sm">
                        <option value="">Selecionar...</option>
                        @foreach ($clientes as $cliente)
                            <option value="{{ $cliente->id }}" @selected((int) old('cliente_id') === (int) $cliente->id)>{{ $cliente->nome }} @if($cliente->nif) ({{ $cliente->nif }}) @endif</option>
                        @endforeach
                    </select>
                </div>
            @endif

            @if ($tipo === 'credito')
                <div>
                    <label for="tipo_correcao" class="block text-sm font-medium text-slate-700">Intenção fiscal</label>
                    <select name="tipo_correcao" id="tipo_correcao" required class="mt-1 block w-full rounded-md border border-slate-300 px-3 py-2 text-sm">
                        <option value="rectificacao" @selected(old('tipo_correcao', 'rectificacao') === 'rectificacao')>Rectificação parcial</option>
                        <option value="anulacao" @selected(old('tipo_correcao') === 'anulacao')>Anulação total da factura</option>
                    </select>
                    <p class="mt-1 text-xs text-slate-500">A anulação total exige reverter todas as linhas e não permite créditos anteriores.</p>
                </div>
            @endif

            <div>
                <label for="motivo" class="block text-sm font-medium text-slate-700">Motivo</label>
                <input type="text" name="motivo" id="motivo" required minlength="3" maxlength="60" value="{{ old('motivo') }}"
                       placeholder="{{ $tipo === 'credito' ? 'Ex.: devolução de mercadoria' : 'Ex.: repasse de despesas' }}"
                       class="mt-1 block w-full rounded-md border border-slate-300 px-3 py-2 text-sm">
            </div>

            <div>
                <div class="flex items-center justify-between">
                    <label class="block text-sm font-medium text-slate-700">Linhas</label>
                    @if ($tipo === 'debito')
                        <button type="button" data-acao="adicionar-linha-nota" class="text-sm font-medium text-indigo-600 hover:text-indigo-500">+ Linha</button>
                    @endif
                </div>

                <div class="mt-2 space-y-2" data-nota-linhas>
                    @foreach ($linhasParaMostrar as $indice => $linha)
                        <div class="grid grid-cols-12 gap-2 rounded-md border border-slate-200 p-2" data-nota-linha data-indice="{{ $indice }}">
                            <input type="text" name="linhas[{{ $indice }}][descricao]" value="{{ $linha['descricao'] ?? '' }}" placeholder="Descrição" required @readonly($tipo === 'credito')
                                   class="col-span-12 sm:col-span-5 rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                            @if ($tipo === 'debito')
                                <label class="col-span-12 text-xs text-slate-600 sm:col-span-4">
                                    Data do facto tributário
                                    <input type="date" name="linhas[{{ $indice }}][tax_point_date]" value="{{ $linha['tax_point_date'] ?? '' }}" required
                                           class="mt-1 w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                                </label>
                            @endif
                            <input type="number" step="0.001" min="0.001" name="linhas[{{ $indice }}][quantidade]" value="{{ $linha['quantidade'] ?? 1 }}" placeholder="Qtd" required
                                   class="col-span-4 sm:col-span-2 rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                            <input type="number" step="0.01" min="0" name="linhas[{{ $indice }}][preco_unitario]" value="{{ $linha['preco_unitario'] ?? 0 }}" placeholder="Preço" required @readonly($tipo === 'credito')
                                   class="col-span-4 sm:col-span-2 rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                            @if ($taxaNaInterface)
                                <input type="number" step="0.01" min="0" max="100" name="linhas[{{ $indice }}][taxa_iva]" value="{{ $linha['taxa_iva'] ?? 0 }}" placeholder="IVA %"
                                       @readonly($tipo === 'credito')
                                       @class(['col-span-3 sm:col-span-2 rounded-md border border-slate-300 px-2 py-1.5 text-sm', 'bg-slate-100 text-slate-500' => $tipo === 'credito'])>
                            @endif
                            <input type="hidden" name="linhas[{{ $indice }}][fatura_linha_id]" value="{{ $linha['fatura_linha_id'] ?? '' }}">
                            @if ($tipo === 'credito')
                                <label class="col-span-6 sm:col-span-3 text-xs text-slate-600">
                                    Tipo de ajuste
                                    <select name="linhas[{{ $indice }}][tipo_ajuste]" class="mt-1 w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                                        <option value="quantidade" @selected(($linha['tipo_ajuste'] ?? 'quantidade') === 'quantidade')>Devolução</option>
                                        <option value="valor" @selected(($linha['tipo_ajuste'] ?? 'quantidade') === 'valor')>Ajuste de valor</option>
                                    </select>
                                </label>
                                <label class="col-span-6 sm:col-span-3 text-xs text-slate-600">
                                    Valor do ajuste (AOA)
                                    <input type="number" step="0.01" min="0.01" name="linhas[{{ $indice }}][valor_ajuste]" value="{{ $linha['valor_ajuste'] ?? '' }}" class="mt-1 w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                                </label>
                            @else
                                <input type="hidden" name="linhas[{{ $indice }}][tipo_ajuste]" value="">
                            @endif
                            @if ($tipo === 'credito')
                                <input type="hidden" name="linhas[{{ $indice }}][produto_id]" value="{{ $linha['produto_id'] ?? '' }}">
                            @else
                                <select name="linhas[{{ $indice }}][produto_id]" required class="col-span-12 rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                                    <option value="">Seleccionar produto/serviço</option>
                                    @foreach ($produtos as $produto)
                                        <option value="{{ $produto->id }}" @selected((string) ($linha['produto_id'] ?? '') === (string) $produto->id)>{{ $produto->nome }} — {{ $produto->codigo }}</option>
                                    @endforeach
                                </select>
                            @endif
                            <input type="hidden" name="linhas[{{ $indice }}][motivo_isencao]" value="{{ $linha['motivo_isencao'] ?? '' }}">
                            @if ($tipo === 'credito' && !empty($linha['motivo_isencao']))
                                <p class="col-span-12 text-xs text-slate-500">{{ $motivosIsencao[$linha['motivo_isencao']] ?? $linha['motivo_isencao'] }}</p>
                            @endif
                            <button type="button" data-acao="remover-linha-nota" class="col-span-1 text-red-500 hover:text-red-700" title="Remover">✕</button>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="rounded-md bg-slate-50 border border-slate-200 p-4 text-sm" data-nota-totais>
                <div class="flex justify-between"><span>Subtotal</span><span data-total-subtotal>0,00 AOA</span></div>
                @if ($taxaNaInterface)
                    <div class="flex justify-between"><span>IVA</span><span data-total-iva>0,00 AOA</span></div>
                @endif
                <div class="mt-1 flex justify-between border-t border-slate-200 pt-1 font-semibold"><span>Total</span><span data-total-geral>0,00 AOA</span></div>
                <p class="mt-2 text-xs text-slate-500">Valores só para conferência: quem calcula e grava é sempre o servidor.</p>
            </div>

            <button type="submit" class="w-full rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500">
                Guardar rascunho
            </button>
        </form>
    </div>
@endsection
