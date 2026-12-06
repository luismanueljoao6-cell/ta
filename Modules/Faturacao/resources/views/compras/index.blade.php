@extends('core::layouts.app')

@section('conteudo')
<div class="mx-auto max-w-7xl space-y-5 px-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-3"><div><h1 class="text-2xl font-bold text-slate-900 dark:text-zinc-100">Compras</h1><p class="text-sm text-slate-500">Regista documentos de fornecedores e acompanha a receção de mercadorias.</p></div><div class="flex gap-2"><a href="{{ route('faturacao.fornecedores.index') }}" class="rounded-md border px-4 py-2 text-sm">Fornecedores</a><a href="{{ route('faturacao.compras.criar') }}" class="rounded-md bg-slate-900 px-4 py-2 text-sm font-semibold text-white">Nova compra</a></div></div>
    @if (session('sucesso'))<div class="rounded-md bg-emerald-50 p-3 text-sm text-emerald-700">{{ session('sucesso') }}</div>@endif
    @can('faturacao.compras.gerir')
    <section class="grid gap-3 sm:grid-cols-3">
        <div class="rounded-lg border bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900"><p class="text-sm text-slate-500">Total por pagar</p><p class="mt-1 text-xl font-bold">{{ number_format((float) $indicadores['saldo_em_divida'], 2, ',', '.') }} Kz</p></div>
        <div class="rounded-lg border bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900"><p class="text-sm text-slate-500">Compras vencidas</p><p class="mt-1 text-xl font-bold">{{ $indicadores['compras_vencidas'] }}</p></div>
        <div class="rounded-lg border bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900"><p class="text-sm text-slate-500">Valor vencido</p><p class="mt-1 text-xl font-bold">{{ number_format((float) $indicadores['saldo_vencido'], 2, ',', '.') }} Kz</p></div>
    </section>
    @endcan
    <form method="GET" class="grid grid-cols-1 gap-2 sm:grid-cols-5">
        <input name="q" value="{{ request('q') }}" placeholder="N.º compra, fornecedor ou referência" class="rounded-md border px-3 py-2">
        @can('faturacao.compras.gerir')
            <select name="estado" class="rounded-md border px-3 py-2">
                <option value="">Todos os estados</option>
                <option value="rascunho" @selected(request('estado')==='rascunho')>Rascunho</option>
                <option value="recebida" @selected(request('estado')==='recebida')>Recebida</option>
                <option value="cancelada" @selected(request('estado')==='cancelada')>Cancelada</option>
            </select>
            <select name="pagamento" class="rounded-md border px-3 py-2">
                <option value="">Todos os pagamentos</option>
                <option value="pendente" @selected(request('pagamento')==='pendente')>Pendente</option>
                <option value="parcial" @selected(request('pagamento')==='parcial')>Parcial</option>
                <option value="pago" @selected(request('pagamento')==='pago')>Pago</option>
            </select>
            <select name="vencimento" class="rounded-md border px-3 py-2">
                <option value="">Todos os vencimentos</option>
                <option value="vencidas" @selected(request('vencimento')==='vencidas')>Vencidas</option>
                <option value="em_dia" @selected(request('vencimento')==='em_dia')>Em dia</option>
            </select>
        @endcan
        <button class="rounded-md bg-slate-900 px-4 py-2 text-white">Filtrar</button>
    </form>
    <div class="overflow-x-auto rounded-lg border bg-white dark:border-zinc-800 dark:bg-zinc-900"><table class="min-w-full text-sm"><thead class="bg-slate-50 text-left dark:bg-zinc-950"><tr><th class="p-3">Número</th><th class="p-3">Fornecedor</th><th class="p-3">Data</th><th class="p-3">Total</th><th class="p-3">Pago</th><th class="p-3">Por pagar</th><th class="p-3">Pagamento</th><th class="p-3">Estado</th><th class="p-3"></th></tr></thead><tbody>
    @forelse ($compras as $compra)<tr class="border-t dark:border-zinc-800"><td class="p-3 font-medium">{{ $compra->numero }}</td><td class="p-3">{{ $compra->fornecedor->nome }}</td><td class="p-3">{{ $compra->data_documento->format('d/m/Y') }}</td><td class="p-3">{{ number_format((float) $compra->total, 2, ',', '.') }} Kz</td><td class="p-3">{{ number_format((float) $compra->total_pago, 2, ',', '.') }} Kz</td><td class="p-3">{{ number_format(max(0, (float) $compra->total - (float) $compra->total_pago), 2, ',', '.') }} Kz</td><td class="p-3">{{ ucfirst($compra->estado_pagamento ?? 'pendente') }}</td><td class="p-3">{{ ucfirst($compra->estado) }}</td><td class="p-3"><a class="font-semibold underline" href="{{ route('faturacao.compras.mostrar', $compra) }}">Abrir</a></td></tr>@empty<tr><td colspan="9" class="p-5 text-center text-slate-500">Ainda não existem compras.</td></tr>@endforelse
    </tbody></table><div class="p-3">{{ $compras->links() }}</div></div>
</div>
@endsection
