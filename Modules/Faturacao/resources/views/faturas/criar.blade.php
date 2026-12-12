@extends('core::layouts.app')

@section('titulo', isset($fatura) ? 'Editar rascunho' : 'Nova fatura')

@section('conteudo')
    @php
        $linhasParaMostrar = old('linhas', $linhasIniciais ?? []);
        if (empty($linhasParaMostrar)) {
            $linhasParaMostrar = [[
                'descricao' => '',
                'quantidade' => 1,
                'preco_unitario_base' => null,
                'preco_unitario' => 0,
                'taxa_iva' => $taxaIvaGeral,
                'operation_type' => 'SG',
                'produto_id' => null,
                'motivo_isencao' => '',
            ]];
        }
    @endphp

    <div class="w-full max-w-3xl"
         data-faturacao-fatura
         data-taxa-padrao="{{ $taxaIvaGeral }}"
         data-aceita-isencao="{{ $aceitaIsencao ? 'true' : 'false' }}">
        <h1 class="text-xl font-semibold text-slate-900">{{ isset($fatura) ? 'Editar rascunho #'.$fatura->id : 'Nova fatura' }}</h1>
        <p class="mt-1 text-sm text-slate-500">Fica como rascunho — só recebe número e assinatura fiscal quando a emitires.</p>

        @if ($errors->any())
            <div class="mt-4 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                <ul class="list-disc space-y-1 pl-4">
                    @foreach ($errors->all() as $erro)
                        <li>{{ $erro }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($emissaoFiscalBloqueada)
            <div role="alert" class="mt-6 rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                <p class="font-semibold">Emissão fiscal indisponível para este regime</p>
                @if ($regimeIva === 'simplificado')
                    <p class="mt-1">No Regime Simplificado, os 7% são apurados sobre os recebimentos e não são IVA a acrescentar a cada linha da factura. A aplicação ainda não implementa o apuramento e a menção fiscal próprios deste regime.</p>
                @elseif ($regimeIva === 'exclusao')
                    <p class="mt-1">O Regime de Exclusão exige a menção fiscal própria e não pode ser tratado como uma isenção comum por linha. Essa representação ainda não está implementada.</p>
                @elseif ($regimeIva === 'transitorio')
                    <p class="mt-1">O Regime Transitório exige enquadramento e tratamento fiscal próprios. A aplicação ainda não implementa as regras necessárias para emitir documentos neste regime.</p>
                @else
                    <p class="mt-1">O regime de IVA configurado não é reconhecido. Confirma o enquadramento fiscal da empresa antes de emitir documentos.</p>
                @endif
                <p class="mt-2">Podes consultar documentos existentes, mas não criar ou editar rascunhos fiscais nesta página até o regime estar correctamente suportado.</p>
            </div>
        @else
        <form method="POST"
              action="{{ isset($fatura) ? route('faturacao.faturas.atualizar', $fatura->id) : route('faturacao.faturas.guardar') }}"
              data-fatura-form
              class="mt-6 space-y-6">
            @csrf
            @isset($fatura)
                @method('PUT')
            @endisset

            <div>
                <label for="cliente_id" class="block text-sm font-medium text-slate-700">Cliente</label>
                <select name="cliente_id" id="cliente_id" required
                        class="mt-1 block w-full rounded-md border border-slate-300 px-3 py-2 text-sm">
                    <option value="">Selecionar...</option>
                    @foreach ($clientes as $cliente)
                        <option value="{{ $cliente->id }}" @selected((int) old('cliente_id', $fatura->cliente_id ?? 0) === (int) $cliente->id)>{{ $cliente->nome }} @if($cliente->nif) ({{ $cliente->nif }}) @endif</option>
                    @endforeach
                </select>
                @if ($clientes->isEmpty())
                    <p class="mt-1 text-xs text-amber-600">Ainda não tens clientes — <a href="{{ route('faturacao.clientes.index') }}" class="underline">cria um primeiro</a>.</p>
                @endif
            </div>

            <section>
                <div class="flex items-center justify-between">
                    <label class="block text-sm font-medium text-slate-700">Linhas</label>
                    <button type="button" data-acao="adicionar-linha-fatura" class="text-sm font-medium text-indigo-600 hover:text-indigo-500">+ Linha</button>
                </div>

                <div class="mt-2 space-y-2" data-fatura-linhas>
                    @foreach ($linhasParaMostrar as $indice => $linha)
                        @php
                            $precoFinal = $linha['preco_unitario'] ?? 0;
                            $precoBase = $linha['preco_unitario_base'] ?? $precoFinal;
                            $taxaLinha = $linha['taxa_iva'] ?? $taxaIvaGeral;
                            $motivoLinha = $linha['motivo_isencao'] ?? '';
                        @endphp
                        <div class="grid grid-cols-12 gap-2 rounded-md border border-slate-200 p-2"
                             data-fatura-linha data-indice="{{ $indice }}">
                            <input type="text" name="linhas[{{ $indice }}][descricao]" value="{{ $linha['descricao'] ?? '' }}" placeholder="Descrição" required
                                   class="col-span-12 rounded-md border border-slate-300 px-2 py-1.5 text-sm sm:col-span-4">
                            <label class="col-span-12 text-xs text-slate-600 sm:col-span-4">
                                Data do facto tributário
                                <input type="date" name="linhas[{{ $indice }}][tax_point_date]" value="{{ $linha['tax_point_date'] ?? '' }}" required
                                       class="mt-1 w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                            </label>
                            <input type="number" name="linhas[{{ $indice }}][quantidade]" value="{{ $linha['quantidade'] ?? 1 }}" step="0.001" min="0.001" placeholder="Qtd" required
                                   class="col-span-4 rounded-md border border-slate-300 px-2 py-1.5 text-sm sm:col-span-1">
                            <input type="number" name="linhas[{{ $indice }}][preco_unitario_base]" value="{{ $precoBase }}" step="0.01" min="0" placeholder="Preço base (opcional)"
                                   class="col-span-4 rounded-md border border-slate-300 px-2 py-1.5 text-sm sm:col-span-2">
                            <input type="number" name="linhas[{{ $indice }}][preco_unitario]" value="{{ $precoFinal }}" step="0.01" min="0" placeholder="Preço final" required
                                   class="col-span-4 rounded-md border border-slate-300 px-2 py-1.5 text-sm sm:col-span-2">
                            <input type="number" name="linhas[{{ $indice }}][taxa_iva]" value="{{ $taxaLinha }}" step="0.01" min="0" max="100" placeholder="IVA %" required
                                   class="col-span-3 rounded-md border border-slate-300 px-2 py-1.5 text-sm sm:col-span-2">
                            <select name="linhas[{{ $indice }}][operation_type]" required
                                    class="col-span-11 rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                                @foreach ($tiposOperacao as $codigo => $rotulo)
                                    <option value="{{ $codigo }}" @selected(($linha['operation_type'] ?? 'SG') === $codigo)>{{ $codigo }} — {{ $rotulo }}</option>
                                @endforeach
                            </select>
                            <select name="linhas[{{ $indice }}][produto_id]" required class="col-span-12 rounded-md border border-slate-300 px-2 py-1.5 text-sm sm:col-span-4">
                                <option value="">Seleccionar produto/serviço</option>
                                @foreach ($produtos as $produto)
                                    <option value="{{ $produto->id }}" @selected((string) ($linha['produto_id'] ?? '') === (string) $produto->id)>{{ $produto->nome }} — {{ $produto->codigo }}</option>
                                @endforeach
                            </select>
                            <button type="button" data-acao="remover-linha-fatura" class="col-span-1 text-red-500 hover:text-red-700" title="Remover" aria-label="Remover linha">✕</button>
                            @if ($aceitaIsencao)
                                <label class="col-span-12" data-fatura-motivo @if ((float) $taxaLinha !== 0.0) hidden @endif>
                                    <span class="sr-only">Motivo de isenção</span>
                                    <select name="linhas[{{ $indice }}][motivo_isencao]"
                                            @disabled((float) $taxaLinha !== 0.0)
                                            @if ((float) $taxaLinha === 0.0) required @endif
                                            class="w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                                        <option value="">Motivo de isenção (Anexo 6.4 AGT)...</option>
                                        @foreach ($motivosIsencao as $codigo => $rotulo)
                                            <option value="{{ $codigo }}" @selected($motivoLinha === $codigo)>{{ $rotulo }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>

            <template data-fatura-template>
                <div class="grid grid-cols-12 gap-2 rounded-md border border-slate-200 p-2"
                     data-fatura-linha data-indice="__INDICE__">
                    <input type="text" name="linhas[__INDICE__][descricao]" placeholder="Descrição" required
                           class="col-span-12 rounded-md border border-slate-300 px-2 py-1.5 text-sm sm:col-span-4">
                    <label class="col-span-12 text-xs text-slate-600 sm:col-span-4">
                        Data do facto tributário
                        <input type="date" name="linhas[__INDICE__][tax_point_date]" required
                               class="mt-1 w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                    </label>
                    <input type="number" name="linhas[__INDICE__][quantidade]" value="1" step="0.001" min="0.001" placeholder="Qtd" required
                           class="col-span-4 rounded-md border border-slate-300 px-2 py-1.5 text-sm sm:col-span-1">
                    <input type="number" name="linhas[__INDICE__][preco_unitario_base]" step="0.01" min="0" placeholder="Preço base (opcional)"
                           class="col-span-4 rounded-md border border-slate-300 px-2 py-1.5 text-sm sm:col-span-2">
                    <input type="number" name="linhas[__INDICE__][preco_unitario]" value="0" step="0.01" min="0" placeholder="Preço final" required
                           class="col-span-4 rounded-md border border-slate-300 px-2 py-1.5 text-sm sm:col-span-2">
                    <input type="number" name="linhas[__INDICE__][taxa_iva]" value="{{ $taxaIvaGeral }}" step="0.01" min="0" max="100" placeholder="IVA %" required
                           class="col-span-3 rounded-md border border-slate-300 px-2 py-1.5 text-sm sm:col-span-2">
                    <select name="linhas[__INDICE__][operation_type]" required
                            class="col-span-11 rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                        @foreach ($tiposOperacao as $codigo => $rotulo)
                            <option value="{{ $codigo }}" @selected($codigo === 'SG')>{{ $codigo }} — {{ $rotulo }}</option>
                        @endforeach
                    </select>
                    <select name="linhas[__INDICE__][produto_id]" required class="col-span-12 rounded-md border border-slate-300 px-2 py-1.5 text-sm sm:col-span-4">
                        <option value="">Seleccionar produto/serviço</option>
                        @foreach ($produtos as $produto)
                            <option value="{{ $produto->id }}">{{ $produto->nome }} — {{ $produto->codigo }}</option>
                        @endforeach
                    </select>
                    <button type="button" data-acao="remover-linha-fatura" class="col-span-1 text-red-500 hover:text-red-700" title="Remover" aria-label="Remover linha">✕</button>
                    @if ($aceitaIsencao)
                        <label class="col-span-12" data-fatura-motivo hidden>
                            <span class="sr-only">Motivo de isenção</span>
                            <select name="linhas[__INDICE__][motivo_isencao]" disabled
                                    class="w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm">
                                <option value="">Motivo de isenção (Anexo 6.4 AGT)...</option>
                                @foreach ($motivosIsencao as $codigo => $rotulo)
                                    <option value="{{ $codigo }}">{{ $rotulo }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                </div>
            </template>

            <div class="rounded-md border border-slate-200 bg-slate-50 p-4 text-sm">
                <div class="flex justify-between"><span>Subtotal</span><span data-fatura-total-subtotal>0,00 AOA</span></div>
                <div class="flex justify-between"><span>Descontos</span><span data-fatura-total-descontos>0,00 AOA</span></div>
                <div class="flex justify-between"><span>IVA</span><span data-fatura-total-iva>0,00 AOA</span></div>
                <div class="mt-1 flex justify-between border-t border-slate-200 pt-1 font-semibold"><span>Total</span><span data-fatura-total-geral>0,00 AOA</span></div>
                <p class="mt-2 text-xs text-slate-500">Os totais apresentados são uma pré-visualização. O servidor calcula e valida os valores fiscais definitivos.</p>
            </div>

            <div>
                <label for="observacoes" class="block text-sm font-medium text-slate-700">Observações (opcional)</label>
                <textarea name="observacoes" id="observacoes" rows="2" class="mt-1 block w-full rounded-md border border-slate-300 px-3 py-2 text-sm">{{ old('observacoes', $fatura->observacoes ?? '') }}</textarea>
            </div>

            <button type="submit" data-fatura-submeter
                    class="w-full rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 disabled:opacity-50">
                {{ isset($fatura) ? 'Guardar alterações' : 'Guardar rascunho' }}
            </button>
        </form>
        @endif
    </div>
@endsection
