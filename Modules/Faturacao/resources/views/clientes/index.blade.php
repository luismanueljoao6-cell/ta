@extends('core::layouts.app')

@section('titulo', 'Clientes')

@section('conteudo')
    <div class="w-full max-w-7xl">
        <h1 class="text-xl font-semibold text-slate-900 dark:text-zinc-100">Clientes</h1>

        <form method="GET" action="{{ route('faturacao.clientes.index') }}" role="search" class="mt-4 flex flex-col gap-2 sm:flex-row">
            <label for="pesquisa-registos" class="sr-only">Pesquisar clientes</label>
            <input id="pesquisa-registos" type="search" name="q" value="{{ request('q') }}" maxlength="100" placeholder="Nome, NIF, telefone ou e-mail" class="w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 sm:max-w-md">
            <button type="submit" class="rounded-md bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-700 dark:bg-zinc-100 dark:text-zinc-900">Pesquisar</button>
            @if (request()->filled('q'))
                <a href="{{ route('faturacao.clientes.index') }}" class="rounded-md border border-slate-300 px-4 py-2 text-center text-sm font-medium text-slate-600 dark:border-zinc-700 dark:text-zinc-300">Limpar</a>
            @endif
        </form>

        @if (session('sucesso'))
            <div class="mt-4 rounded-md bg-emerald-50 border border-emerald-200 px-4 py-3 text-sm text-emerald-700">
                {{ session('sucesso') }}
            </div>
        @endif

        <details class="mt-4 group" @if ($errors->any()) open @endif>
            <summary class="w-fit cursor-pointer list-none text-sm font-medium text-indigo-600 hover:text-indigo-500">
                <span class="group-open:hidden">+ Novo cliente</span>
                <span class="hidden group-open:inline">− Fechar</span>
            </summary>

            <form method="POST" action="{{ route('faturacao.clientes.store') }}"
                  class="mt-3 grid grid-cols-1 gap-3 rounded-lg border border-slate-200 bg-white p-4 sm:grid-cols-2 dark:bg-zinc-900 dark:border-zinc-800">
                @csrf

                @if ($errors->any())
                    <div role="alert" class="sm:col-span-2 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
                        <p class="font-semibold">Verifica os dados do cliente:</p>
                        <ul class="mt-1 list-disc pl-5">
                            @foreach ($errors->all() as $erro)
                                <li>{{ $erro }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <input name="nome" value="{{ old('nome') }}" placeholder="Nome" required maxlength="255"
                       class="rounded-md border border-slate-300 px-3 py-2 text-sm sm:col-span-2 dark:border-zinc-700">
                <input name="nif" value="{{ old('nif') }}" placeholder="NIF (opcional — consumidor final)" maxlength="20"
                       class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <input name="telefone" value="{{ old('telefone') }}" placeholder="Telefone" maxlength="30"
                       class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <input name="email" type="email" value="{{ old('email') }}" placeholder="E-mail" maxlength="255"
                       class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <input name="morada" value="{{ old('morada') }}" placeholder="Morada" maxlength="255"
                       class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <input name="saft_account_id" value="{{ old('saft_account_id') }}" placeholder="Conta contabilística (SAF-T, opcional)" maxlength="30"
                       class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <input name="morada_detalhe" value="{{ old('morada_detalhe') }}" placeholder="Morada detalhada (SAF-T)" maxlength="200" required
                       class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <input name="morada_cidade" value="{{ old('morada_cidade') }}" placeholder="Cidade / município (SAF-T)" maxlength="50" required
                       class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <input name="morada_codigo_postal" value="{{ old('morada_codigo_postal') }}" placeholder="Código postal (opcional)" maxlength="20"
                       class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <input name="morada_provincia" value="{{ old('morada_provincia') }}" placeholder="Província (opcional)" maxlength="50"
                       class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <input name="pais" value="{{ old('pais', 'AO') }}" placeholder="País ISO (AO)" maxlength="2" pattern="[A-Za-z]{2}" required
                       class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-zinc-700">
                <label class="sm:col-span-2 flex items-center gap-2 text-sm text-slate-700 dark:text-zinc-200">
                    <input type="checkbox" name="saft_self_billing_indicator" value="1" @checked(old('saft_self_billing_indicator'))>
                    Cliente sujeito a autofaturação
                </label>
                <button type="submit"
                        class="sm:col-span-2 rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">
                    Guardar cliente
                </button>
            </form>
        </details>

        <div class="mt-6 divide-y divide-slate-200 rounded-lg border border-slate-200 bg-white dark:bg-zinc-900 dark:border-zinc-800 dark:divide-zinc-800">
            @forelse ($clientes as $cliente)
                <div class="flex items-center justify-between px-4 py-3">
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium text-slate-900 dark:text-zinc-100">{{ $cliente->nome }}</p>
                        <p class="text-xs text-slate-500 dark:text-zinc-400">{{ $cliente->nif ?? 'Consumidor final' }}</p>
                        @can('faturacao.catalogo.gerir')
                            <details class="mt-2">
                                <summary class="cursor-pointer text-xs font-medium text-indigo-600">Completar dados SAF-T</summary>
                                <form method="POST" action="{{ route('faturacao.clientes.saft.update', $cliente->id) }}" class="mt-2 grid grid-cols-1 gap-2 rounded-md border border-slate-200 p-3 sm:grid-cols-2">
                                    @csrf
                                    @method('PUT')
                                    <input name="saft_account_id" value="{{ $cliente->saft_account_id }}" placeholder="Conta contabilística (opcional)" maxlength="30" class="rounded-md border border-slate-300 px-2 py-1.5 text-xs">
                                    <input name="morada_detalhe" value="{{ $cliente->morada_detalhe }}" placeholder="Morada detalhada" required maxlength="200" class="rounded-md border border-slate-300 px-2 py-1.5 text-xs">
                                    <input name="morada_cidade" value="{{ $cliente->morada_cidade }}" placeholder="Cidade / município" required maxlength="50" class="rounded-md border border-slate-300 px-2 py-1.5 text-xs">
                                    <input name="morada_codigo_postal" value="{{ $cliente->morada_codigo_postal }}" placeholder="Código postal" maxlength="20" class="rounded-md border border-slate-300 px-2 py-1.5 text-xs">
                                    <input name="morada_provincia" value="{{ $cliente->morada_provincia }}" placeholder="Província" maxlength="50" class="rounded-md border border-slate-300 px-2 py-1.5 text-xs">
                                    <input name="pais" value="{{ $cliente->pais ?: 'AO' }}" placeholder="País ISO" required maxlength="2" pattern="[A-Za-z]{2}" class="rounded-md border border-slate-300 px-2 py-1.5 text-xs">
                                    <label class="flex items-center gap-2 text-xs sm:col-span-2">
                                        <input type="hidden" name="saft_self_billing_indicator" value="0">
                                        <input type="checkbox" name="saft_self_billing_indicator" value="1" @checked((bool) $cliente->saft_self_billing_indicator)>
                                        Sujeito a autofaturação
                                    </label>
                                    <button type="submit" class="rounded-md bg-indigo-600 px-3 py-2 text-xs font-semibold text-white sm:col-span-2">Guardar dados SAF-T</button>
                                </form>
                            </details>
                        @endcan
                    </div>
                    @can('faturacao.documentos.ver')
                        <a href="{{ route('faturacao.clientes.conta-corrente', $cliente) }}"
                           class="text-xs font-medium text-indigo-600 hover:text-indigo-500">
                            Conta corrente →
                        </a>
                    @endcan
                </div>
            @empty
                <p class="px-4 py-6 text-center text-sm text-slate-500 dark:text-zinc-400">Ainda não tens clientes.</p>
            @endforelse
        </div>

        {{ $clientes->links() }}
    </div>
@endsection
