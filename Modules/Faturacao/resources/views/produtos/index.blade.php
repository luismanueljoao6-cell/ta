@extends('core::layouts.app')

@section('titulo', 'Produtos e serviços')

@section('conteudo')
    <div class="w-full max-w-7xl space-y-5">
        <div>
            <h1 class="text-xl font-semibold text-slate-900 dark:text-zinc-100">Produtos e serviços</h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-zinc-400">Organiza o catálogo por categoria e identifica artigos através do código de barras.</p>
        </div>

        <form method="GET" action="{{ route('faturacao.produtos.index') }}" role="search" class="mt-4 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
            <label for="pesquisa-registos" class="sr-only">Pesquisar produtos</label>
            <input id="pesquisa-registos" type="search" name="q" value="{{ request('q') }}" maxlength="100" placeholder="Nome, código interno ou código de barras" class="w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 sm:max-w-md">
            <select name="categoria_id" aria-label="Filtrar por categoria" class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100">
                <option value="">Todas as categorias</option>
                @foreach ($categorias as $categoria)
                    <option value="{{ $categoria->id }}" @selected((string) request('categoria_id') === (string) $categoria->id)>{{ $categoria->nome }}</option>
                @endforeach
            </select>
            <select name="stock" aria-label="Filtrar por disponibilidade de stock" class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100">
                <option value="">Todos os níveis de stock</option>
                <option value="baixo" @selected(request('stock') === 'baixo')>Stock baixo</option>
                <option value="sem_stock" @selected(request('stock') === 'sem_stock')>Sem stock</option>
            </select>
            <div class="flex gap-2">
                <button type="submit" class="rounded-md bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-700 dark:bg-zinc-100 dark:text-zinc-900">Filtrar</button>
                @if (request()->anyFilled(['q', 'categoria_id', 'stock']))
                    <a href="{{ route('faturacao.produtos.index') }}" class="rounded-md border border-slate-300 px-4 py-2 text-center text-sm font-medium text-slate-600 dark:border-zinc-700 dark:text-zinc-300">Limpar</a>
                @endif
            </div>
        </form>

        @if (session('sucesso'))
            <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
                {{ session('sucesso') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
                @foreach ($errors->all() as $erro)
                    <p>{{ $erro }}</p>
                @endforeach
            </div>
        @endif

        @can('faturacao.catalogo.gerir')
        <div class="grid gap-4 lg:grid-cols-2">
            <form method="POST" action="{{ route('faturacao.produtos.store') }}" class="grid grid-cols-1 gap-3 rounded-lg border border-slate-200 bg-white p-4 sm:grid-cols-2 dark:bg-zinc-900 dark:border-zinc-800">
                @csrf
                <h2 class="font-semibold text-slate-900 sm:col-span-2 dark:text-zinc-100">Novo produto ou serviço</h2>
                <input name="nome" value="{{ old('nome') }}" placeholder="Nome" required maxlength="255" class="rounded-md border border-slate-300 px-3 py-2 text-sm sm:col-span-2 dark:border-zinc-700">
                <input name="codigo" value="{{ old('codigo') }}" placeholder="Código interno" maxlength="50" required class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <input name="saft_product_number_code" value="{{ old('saft_product_number_code') }}" placeholder="Código numérico SAF-T" maxlength="60" required class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <select name="saft_product_type" required class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                    <option value="">Tipo SAF-T</option>
                    <option value="P" @selected(old('saft_product_type') === 'P')>P — Produto</option>
                    <option value="S" @selected(old('saft_product_type') === 'S')>S — Serviço</option>
                    <option value="O" @selected(old('saft_product_type') === 'O')>O — Outros</option>
                    <option value="E" @selected(old('saft_product_type') === 'E')>E — Imposto especial de consumo</option>
                    <option value="I" @selected(old('saft_product_type') === 'I')>I — Imposto / encargo parafiscal</option>
                </select>
                <input name="codigo_barras" value="{{ old('codigo_barras') }}" placeholder="Código de barras (GTIN)" inputmode="numeric" pattern="[0-9]{8}|[0-9]{12}|[0-9]{13}|[0-9]{14}" class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <select name="categoria_id" class="rounded-md border border-slate-300 px-3 py-2 text-sm sm:col-span-2 dark:border-zinc-700">
                    <option value="">Sem categoria</option>
                    @foreach ($categorias as $categoria)
                        <option value="{{ $categoria->id }}" @selected(old('categoria_id') == $categoria->id)>{{ $categoria->nome }}</option>
                    @endforeach
                </select>
                <input name="unidade" value="{{ old('unidade', 'un') }}" placeholder="Unidade (un, hora, kg...)" class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <input name="preco_unitario" value="{{ old('preco_unitario') }}" type="number" step="0.01" min="0" placeholder="Preço unitário" required class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <input name="taxa_iva" value="{{ old('taxa_iva') }}" type="number" step="0.01" min="0" max="100" placeholder="IVA % (vazio = geral)" class="rounded-md border border-slate-300 px-3 py-2 text-sm sm:col-span-2 dark:border-zinc-700">
                <label class="flex items-center gap-2 text-sm text-slate-700 sm:col-span-2 dark:text-zinc-200"><input type="checkbox" name="controla_stock" value="1" @checked(old('controla_stock'))> Este produto controla stock</label>
                <input name="stock_minimo" value="{{ old('stock_minimo', '0.000') }}" type="number" step="0.001" min="0" placeholder="Stock mínimo (opcional)" class="rounded-md border border-slate-300 px-3 py-2 text-sm sm:col-span-2 dark:border-zinc-700">
                <button type="submit" class="rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white sm:col-span-2">Guardar produto</button>
            </form>

            <form method="POST" action="{{ route('faturacao.produtos.categorias.store') }}" class="grid grid-cols-1 gap-3 rounded-lg border border-slate-200 bg-white p-4 dark:bg-zinc-900 dark:border-zinc-800">
                @csrf
                <h2 class="font-semibold text-slate-900 dark:text-zinc-100">Nova categoria</h2>
                <input name="nome" placeholder="Nome da categoria" required maxlength="120" class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <textarea name="descricao" placeholder="Descrição (opcional)" maxlength="500" rows="3" class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700"></textarea>
                <button type="submit" class="rounded-md border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 dark:border-zinc-700 dark:text-zinc-200">Criar categoria</button>
                <p class="text-xs text-slate-500 dark:text-zinc-400">As categorias pertencem apenas à empresa atual.</p>
            </form>
        </div>
        @endcan

        <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white dark:bg-zinc-900 dark:border-zinc-800">
            <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-zinc-800">
                <thead class="bg-slate-50 text-left text-xs uppercase text-slate-500 dark:bg-zinc-950 dark:text-zinc-400">
                    <tr>
                        <th class="px-4 py-3">Produto/serviço</th>
                        <th class="px-4 py-3">Código</th>
                        <th class="px-4 py-3">Categoria</th>
                        <th class="px-4 py-3">Stock</th>
                        <th class="px-4 py-3 text-right">Preço</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-zinc-800">
                    @forelse ($produtos as $produto)
                        <tr>
                            <td class="px-4 py-3 font-medium text-slate-900 dark:text-zinc-100">{{ $produto->nome }}</td>
                            <td class="px-4 py-3 text-slate-500 dark:text-zinc-400">{{ $produto->codigo_barras ?: $produto->codigo ?: '—' }}</td>
                            <td class="px-4 py-3 text-slate-500 dark:text-zinc-400">{{ $produto->categoria?->nome ?: 'Sem categoria' }}</td>
                            <td class="px-4 py-3 text-slate-500 dark:text-zinc-400">{{ $produto->controla_stock ? number_format((float) ($produto->stockSaldo?->quantidade ?? 0), 3, ',', '.') : '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-right">{{ number_format((float) $produto->preco_unitario, 2, ',', '.') }} Kz</td>
                        </tr>
                        @can('faturacao.catalogo.gerir')
                            <tr>
                                <td colspan="5" class="px-4 py-2">
                                    <details>
                                        <summary class="cursor-pointer text-xs font-medium text-indigo-600">Completar classificação SAF-T</summary>
                                        <form method="POST" action="{{ route('faturacao.produtos.saft.update', $produto->id) }}" class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3">
                                            @csrf
                                            @method('PUT')
                                            <select name="saft_product_type" required class="rounded-md border border-slate-300 px-2 py-1.5 text-xs">
                                                <option value="P" @selected($produto->saft_product_type === 'P')>P — Produto</option>
                                                <option value="S" @selected($produto->saft_product_type === 'S')>S — Serviço</option>
                                                <option value="O" @selected($produto->saft_product_type === 'O')>O — Outros</option>
                                                <option value="E" @selected($produto->saft_product_type === 'E')>E — IEC</option>
                                                <option value="I" @selected($produto->saft_product_type === 'I')>I — Outros impostos/encargos</option>
                                            </select>
                                            <input name="saft_product_number_code" value="{{ $produto->saft_product_number_code }}" placeholder="ProductNumberCode SAF-T" maxlength="60" required class="rounded-md border border-slate-300 px-2 py-1.5 text-xs">
                                            <button type="submit" class="rounded-md bg-indigo-600 px-3 py-2 text-xs font-semibold text-white">Guardar classificação</button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @endcan
                    @empty
                        <tr><td colspan="5" class="px-4 py-8 text-center text-slate-500 dark:text-zinc-400">Ainda não tens produtos ou serviços.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $produtos->links() }}
    </div>
@endsection
