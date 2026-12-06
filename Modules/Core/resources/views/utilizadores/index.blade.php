@extends('core::layouts.app')

@section('titulo', 'Utilizadores')

@section('conteudo')
    <div class="mx-auto w-full max-w-2xl">
        <h1 class="text-xl font-semibold text-slate-900">Utilizadores</h1>
        <p class="mt-1 text-sm text-slate-500">Quem tem acesso à conta da tua empresa.</p>

        @if ($errors->any())
            <div class="mt-4 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                <ul class="list-disc space-y-1 pl-4">
                    @foreach ($errors->all() as $erro)
                        <li>{{ $erro }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="mt-4" data-core-convite data-inicial-aberto="{{ ($errors->any() || old('email')) ? 'true' : 'false' }}">
            <button type="button" data-core-convite-toggle
                    aria-expanded="{{ ($errors->any() || old('email')) ? 'true' : 'false' }}"
                    class="text-sm font-medium text-indigo-600 hover:text-indigo-500">
                <span data-core-convite-label>{{ ($errors->any() || old('email')) ? '− Fechar' : '+ Convidar utilizador' }}</span>
            </button>

            <form @if (! ($errors->any() || old('email'))) hidden @endif data-core-convite-form
                  method="POST" action="{{ route('core.utilizadores.store') }}"
                  class="mt-3 grid grid-cols-1 gap-3 rounded-lg border border-slate-200 bg-white p-4">
                @csrf
                <input name="name" value="{{ old('name') }}" placeholder="Nome (opcional)"
                       class="rounded-md border border-slate-300 px-3 py-2 text-sm">
                <input name="email" type="email" value="{{ old('email') }}" placeholder="E-mail" required
                       class="rounded-md border border-slate-300 px-3 py-2 text-sm">
                <label class="grid gap-1 text-sm text-slate-600">
                    Papel
                    <select name="papel" required class="rounded-md border border-slate-300 px-3 py-2 text-sm">
                        @if (auth()->user()->hasRole('Administrador'))
                            <option value="Administrador" @selected(old('papel') === 'Administrador')>Administrador</option>
                            <option value="Gestor" @selected(old('papel') === 'Gestor')>Gestor</option>
                        @endif
                        <option value="Operador" @selected(old('papel', 'Utilizador') === 'Operador')>Operador</option>
                        <option value="Utilizador" @selected(old('papel', 'Utilizador') === 'Utilizador')>Utilizador</option>
                    </select>
                </label>
                <p class="text-xs text-slate-400">O colega recebe um e-mail com uma ligação para escolher a própria palavra-passe. A ligação expira e só pode ser usada uma vez.</p>
                <button type="submit" class="rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">
                    Enviar convite
                </button>
            </form>
        </div>

        @if ($convites->isNotEmpty())
            <h2 class="mt-6 text-sm font-semibold text-slate-700">Convites pendentes</h2>
            <div class="mt-2 divide-y divide-slate-200 rounded-lg border border-slate-200 bg-white">
                @foreach ($convites as $convite)
                    <div class="flex items-center justify-between px-4 py-3">
                        <div>
                            <p class="text-sm font-medium text-slate-900">
                                {{ $convite->email }}
                                <span class="text-xs font-normal text-slate-400">({{ $convite->papel ?? ($convite->administrador ? 'Administrador' : 'Utilizador') }})</span>
                            </p>
                            <p class="text-xs text-slate-500">Expira a {{ $convite->expires_at->format('d/m/Y') }}</p>
                        </div>
                        @if (auth()->user()->hasRole('Administrador') || ! in_array(($convite->papel ?? ($convite->administrador ? 'Administrador' : 'Utilizador')), ['Administrador', 'Gestor'], true))
                            <form method="POST" action="{{ route('core.convites.revogar', $convite) }}">
                                @csrf
                                <button type="submit" class="text-xs font-medium text-red-600 hover:text-red-500">Revogar</button>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif

        <div class="mt-6 divide-y divide-slate-200 rounded-lg border border-slate-200 bg-white">
            @foreach ($utilizadores as $utilizador)
                <div class="flex items-center justify-between px-4 py-3">
                    <div>
                        <p class="text-sm font-medium {{ $utilizador->ativo ? 'text-slate-900' : 'text-slate-400 line-through' }}">
                            {{ $utilizador->name }}
                            @if ($utilizador->id === auth()->id())
                                <span class="text-xs font-normal text-slate-400">(tu)</span>
                            @endif
                        </p>
                        <p class="text-xs text-slate-500">{{ $utilizador->email }}</p>
                        @if ($utilizador->two_factor_confirmed_at)
                            <p class="text-xs text-emerald-600">2FA ativo</p>
                        @elseif ($utilizador->two_factor_secret)
                            <p class="text-xs text-amber-600">Ativação 2FA pendente</p>
                        @endif

                        @php
                            $resumoAcesso = $capacidadesPorUtilizador->get($utilizador->id);
                            $quantidadeCapacidades = $resumoAcesso['capacidades']->sum(fn ($grupo) => $grupo->count());
                        @endphp
                        <div class="mt-2 text-xs text-slate-600">
                            <p><span class="font-medium">Papel:</span>
                                {{ $resumoAcesso['papeis']->isNotEmpty() ? $resumoAcesso['papeis']->implode(', ') : 'Sem papel atribuído' }}
                            </p>

                            @php
                                $papelGlobalAtual = $resumoAcesso['papeis']->first(
                                    fn ($papel) => in_array($papel, ['Administrador', 'Gestor', 'Operador', 'Utilizador'], true)
                                );
                            @endphp
                            @can('changeRole', $utilizador)
                                <form method="POST" action="{{ route('core.utilizadores.papel', $utilizador) }}" class="mt-2 flex flex-wrap items-center gap-2">
                                    @csrf
                                    @method('PUT')
                                    <label for="papel-{{ $utilizador->id }}" class="font-medium">Alterar papel</label>
                                    <select id="papel-{{ $utilizador->id }}" name="papel" required class="rounded-md border border-slate-300 px-2 py-1 text-xs">
                                        @if (auth()->user()->hasRole('Administrador'))
                                            <option value="Administrador" @selected($papelGlobalAtual === 'Administrador')>Administrador</option>
                                            <option value="Gestor" @selected($papelGlobalAtual === 'Gestor')>Gestor</option>
                                        @endif
                                        <option value="Operador" @selected($papelGlobalAtual === 'Operador')>Operador</option>
                                        <option value="Utilizador" @selected($papelGlobalAtual === 'Utilizador' || $papelGlobalAtual === null)>Utilizador</option>
                                    </select>
                                    <button type="submit" class="font-medium text-indigo-600 hover:text-indigo-500">Guardar papel</button>
                                </form>
                            @endcan

                            @if (! $utilizador->ativo)
                                <p class="mt-1 text-slate-400">Conta inativa; sem capacidades efetivas.</p>
                            @elseif ($quantidadeCapacidades > 0)
                                <details class="mt-1">
                                    <summary class="cursor-pointer font-medium text-indigo-600">
                                        Ver capacidades efetivas ({{ $quantidadeCapacidades }})
                                    </summary>
                                    <div class="mt-2 space-y-2 pl-2">
                                        @foreach ($resumoAcesso['capacidades'] as $modulo => $capacidadesModulo)
                                            <div>
                                                <p class="font-semibold capitalize text-slate-700">{{ $modulo }}</p>
                                                <ul class="list-disc space-y-1 pl-4 text-slate-500">
                                                    @foreach ($capacidadesModulo as $capacidade)
                                                        <li>{{ $capacidade['descricao'] }}</li>
                                                    @endforeach
                                                </ul>
                                            </div>
                                        @endforeach
                                    </div>
                                </details>
                            @else
                                <p class="mt-1 text-slate-400">Sem capacidades catalogadas.</p>
                            @endif
                        </div>

                        @if (auth()->user()->can('core.utilizadores.permissoes.delegar') && $utilizador->id !== auth()->id() && ! $utilizador->hasRole('Administrador'))
                            @php
                                $papeisAlvo = $utilizador->getRoleNames()->all();
                                $tetoAlvo = collect($papeisAlvo)
                                    ->flatMap(fn ($papel) => $permissoesPorPapel[$papel] ?? [])
                                    ->unique()
                                    ->values();
                                $permissoesAtivas = $concessoes->get($utilizador->id, collect());
                                $permissoesDisponiveis = collect($permissoesDelegaveis)
                                    ->intersect($tetoAlvo)
                                    ->reject(fn ($permissao) => $utilizador->can($permissao))
                                    ->values();
                            @endphp

                            @foreach ($permissoesAtivas as $concessao)
                                <div class="mt-1 flex items-center gap-2 text-xs text-slate-500">
                                    <span>{{ $concessao->permissao->name }}</span>
                                    <form method="POST" action="{{ route('core.utilizadores.permissoes.revogar', $concessao) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="font-medium text-red-600 hover:text-red-500">Revogar</button>
                                    </form>
                                </div>
                            @endforeach

                            @if ($permissoesDisponiveis->isNotEmpty())
                                <form method="POST" action="{{ route('core.utilizadores.permissoes.conceder', $utilizador) }}" class="mt-2 flex flex-wrap items-center gap-2">
                                    @csrf
                                    <select name="permissao" required class="rounded-md border border-slate-300 px-2 py-1 text-xs">
                                        @foreach ($permissoesDisponiveis as $permissao)
                                            <option value="{{ $permissao }}">{{ $permissao }}</option>
                                        @endforeach
                                    </select>
                                    <input name="motivo" maxlength="500" placeholder="Motivo (opcional)" class="w-40 rounded-md border border-slate-300 px-2 py-1 text-xs">
                                    <button type="submit" class="text-xs font-medium text-indigo-600 hover:text-indigo-500">Conceder</button>
                                </form>
                            @endif
                        @endif
                    </div>

                    @if ($utilizador->id !== auth()->id() && (auth()->user()->hasRole('Administrador') || (! $utilizador->hasRole('Administrador') && ! $utilizador->hasRole('Gestor'))))
                        @if (auth()->user()->can('core.utilizadores.2fa.repor') && ($utilizador->two_factor_confirmed_at || $utilizador->two_factor_secret))
                            <form method="POST" action="{{ route('core.utilizadores.repor-2fa', $utilizador) }}" class="mr-3 flex items-center gap-2">
                                @csrf
                                <input type="password" name="password" autocomplete="current-password" required
                                       placeholder="A tua palavra-passe" aria-label="Confirma a tua palavra-passe"
                                       class="w-36 rounded-md border border-slate-300 px-2 py-1 text-xs">
                                <button type="submit" class="text-xs font-medium text-amber-700 hover:text-amber-600">Repor 2FA</button>
                            </form>
                        @endif
                        <form method="POST" action="{{ route('core.utilizadores.alternar-ativo', $utilizador) }}">
                            @csrf
                            <input type="hidden" name="ativo" value="{{ $utilizador->ativo ? 0 : 1 }}">
                            <button type="submit" class="text-xs font-medium {{ $utilizador->ativo ? 'text-red-600 hover:text-red-500' : 'text-emerald-600 hover:text-emerald-500' }}">
                                {{ $utilizador->ativo ? 'Desativar' : 'Reativar' }}
                            </button>
                        </form>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
@endsection
