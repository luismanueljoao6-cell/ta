/**
 * Interações do Core sem Alpine, eval ou código inline.
 * Os módulos ainda não migrados continuam a carregar Alpine no layout partilhado.
 */
const chaveTema = 'tema';

function alternarTema() {
    const escuro = document.documentElement.classList.toggle('dark');
    try {
        window.localStorage.setItem(chaveTema, escuro ? 'escuro' : 'claro');
    } catch {
        // O tema continua funcional durante a sessão mesmo sem acesso ao storage.
    }
}

function inicializarMenuCore() {
    const raiz = document.querySelector('[data-core-menu]');
    if (!raiz) return;

    const painel = raiz.querySelector('[data-core-menu-sidebar]');
    const fundo = raiz.querySelector('[data-core-menu-overlay]');
    const abrir = raiz.querySelector('[data-core-menu-open]');
    const fechar = raiz.querySelector('[data-core-menu-close]');
    if (!painel || !fundo || !abrir || !fechar) return;

    const definirAberto = (aberto) => {
        painel.classList.toggle('translate-x-0', aberto);
        painel.classList.toggle('-translate-x-full', !aberto);
        fundo.hidden = !aberto;
        abrir.setAttribute('aria-expanded', String(aberto));
        document.body.classList.toggle('overflow-hidden', aberto);
    };

    abrir.addEventListener('click', () => definirAberto(true));
    fechar.addEventListener('click', () => definirAberto(false));
    fundo.addEventListener('click', () => definirAberto(false));
    document.addEventListener('keydown', (evento) => {
        if (evento.key === 'Escape') definirAberto(false);
    });
    painel.querySelectorAll('a').forEach((ligacao) => {
        ligacao.addEventListener('click', () => definirAberto(false));
    });
}

function inicializarConvitesCore() {
    const raiz = document.querySelector('[data-core-convite]');
    if (!raiz) return;

    const botao = raiz.querySelector('[data-core-convite-toggle]');
    const formulario = raiz.querySelector('[data-core-convite-form]');
    const rotulo = raiz.querySelector('[data-core-convite-label]');
    if (!botao || !formulario || !rotulo) return;

    const definirAberto = (aberto) => {
        formulario.hidden = !aberto;
        botao.setAttribute('aria-expanded', String(aberto));
        rotulo.textContent = aberto ? '− Fechar' : '+ Convidar utilizador';
    };

    definirAberto(raiz.dataset.inicialAberto === 'true');
    botao.addEventListener('click', () => {
        definirAberto(formulario.hidden);
    });
}

function inicializarSelecaoServicos() {
    const grupo = document.querySelector('[data-core-servicos]');
    if (!grupo) return;

    const caixas = [...grupo.querySelectorAll('[data-core-servico]')];
    const caixaFaturacao = caixas.find((caixa) => caixa.value === 'faturacao');
    const servicosDependentes = caixas.filter((caixa) => ['atelier', 'estudio'].includes(caixa.value));
    if (!caixaFaturacao) return;

    const sincronizar = () => {
        const faturacaoObrigatoria = servicosDependentes.some((caixa) => caixa.checked);
        if (faturacaoObrigatoria) caixaFaturacao.checked = true;
        caixaFaturacao.disabled = faturacaoObrigatoria;
        caixaFaturacao.setAttribute('aria-disabled', String(faturacaoObrigatoria));
    };

    caixas.forEach((caixa) => caixa.addEventListener('change', sincronizar));
    sincronizar();
}

document.addEventListener('click', (evento) => {
    if (!(evento.target instanceof Element)) return;
    const imprimirProforma = evento.target.closest('[data-acao="imprimir-proforma"]');
    if (imprimirProforma) window.print();

    const removerLinhaOrcamento = evento.target.closest('[data-acao="remover-linha-orcamento"]');
    if (removerLinhaOrcamento) removerLinhaOrcamento.closest('.linha-orcamento')?.remove();

    const botaoTema = evento.target.closest('[data-acao="alternar-tema"]');
    if (botaoTema) alternarTema();

    const fecharAviso = evento.target.closest('[data-core-dismiss]');
    if (fecharAviso) fecharAviso.closest('[role="status"], [role="alert"]')?.remove();

    const botaoMostrar = evento.target.closest('[data-core-password-toggle]');
    if (botaoMostrar) {
        const campo = document.getElementById(botaoMostrar.getAttribute('aria-controls'));
        if (campo instanceof HTMLInputElement) {
            const mostrar = campo.type === 'password';
            campo.type = mostrar ? 'text' : 'password';
            botaoMostrar.textContent = mostrar ? 'Ocultar' : 'Mostrar';
            botaoMostrar.setAttribute('aria-pressed', String(mostrar));
        }
    }
});

document.addEventListener('change', (evento) => {
    if (!(evento.target instanceof Element)) return;
    const filtro = evento.target.closest('[data-acao="filtrar-estado"]');
    if (!filtro) return;
    const secao = filtro.closest('section');
    if (!secao) return;
    const estado = filtro.value;
    secao.querySelectorAll('tbody tr[data-estado]').forEach((linha) => {
        linha.hidden = Boolean(estado) && linha.dataset.estado !== estado;
    });
});

document.addEventListener('submit', (evento) => {
    if (!(evento.target instanceof HTMLFormElement)) return;
    const mensagem = evento.target.dataset.confirmar;
    if (mensagem && !window.confirm(mensagem)) evento.preventDefault();
});

inicializarMenuCore();
inicializarSelecaoServicos();
inicializarConvitesCore();


function inicializarFormulariosOrcamento() {
    document.querySelectorAll('[data-faturacao-orcamento]').forEach((raiz) => {
        const lista = raiz.querySelector('#linhas');
        const botaoAdicionar = raiz.querySelector('#adicionar-linha');
        if (!lista || !botaoAdicionar) return;

        let config;
        try { config = JSON.parse(raiz.dataset.config || '{}'); } catch { return; }
        let indice = Number(config.indiceInicial ?? lista.querySelectorAll('.linha-orcamento, .grid').length);
        const taxas = config.taxasIva || [];
        const motivos = config.motivosIsencao || {};
        const tipos = config.tiposOperacaoAgt || [];

        const sincronizarMotivo = (bloco) => {
            const taxa = bloco.querySelector('.campo-taxa');
            const campo = bloco.querySelector('.campo-motivo');
            const select = campo?.querySelector('select');
            if (!taxa || !campo || !select) return;
            const isento = Number(taxa.value) === 0;
            campo.hidden = !isento;
            select.required = isento;
            if (!isento) select.value = '';
        };

        lista.querySelectorAll('.linha-orcamento, .grid').forEach((bloco) => {
            const taxa = bloco.querySelector('.campo-taxa');
            if (!taxa) return;
            taxa.addEventListener('change', () => sincronizarMotivo(bloco));
            sincronizarMotivo(bloco);
        });

        botaoAdicionar.addEventListener('click', () => {
            if (lista.querySelectorAll('.linha-orcamento, .grid').length >= 100) return;
            const bloco = document.createElement('div');
            bloco.className = 'linha-orcamento grid grid-cols-1 gap-2 rounded-lg border border-slate-200 p-3 sm:grid-cols-12 dark:border-zinc-700';

            const campo = (nome, tipo, placeholder, classe) => {
                const el = document.createElement('input');
                el.name = 'linhas[' + indice + '][' + nome + ']';
                el.type = tipo;
                el.placeholder = placeholder;
                el.className = classe + ' rounded-lg border-slate-300 dark:bg-zinc-800';
                el.required = true;
                if (nome === 'quantidade') { el.min = '0.001'; el.step = '0.001'; el.value = '1'; }
                if (nome === 'preco_unitario') { el.min = '0'; el.step = '0.01'; }
                return el;
            };
            bloco.append(
                campo('descricao', 'text', 'Descrição', 'sm:col-span-5'),
                campo('quantidade', 'number', 'Qtd.', 'sm:col-span-2'),
                campo('preco_unitario', 'number', 'Preço unitário', 'sm:col-span-3')
            );

            const taxa = document.createElement('select');
            taxa.name = 'linhas[' + indice + '][taxa_iva]';
            taxa.className = 'campo-taxa sm:col-span-2 rounded-lg border-slate-300 dark:bg-zinc-800';
            taxas.forEach((valor) => {
                const opcao = document.createElement('option');
                opcao.value = valor;
                opcao.textContent = valor + '% IVA';
                if (Number(valor) === Number(config.taxaPadrao)) opcao.selected = true;
                taxa.appendChild(opcao);
            });
            bloco.appendChild(taxa);

            const operacao = document.createElement('input');
            operacao.type = 'hidden';
            operacao.name = 'linhas[' + indice + '][operation_type]';
            operacao.value = 'SG';
            bloco.appendChild(operacao);

            if (tipos.length) {
                const label = document.createElement('label');
                label.className = 'text-xs sm:col-span-6';
                label.textContent = 'Tipo de operação AGT';
                const select = document.createElement('select');
                select.name = operacao.name;
                select.required = true;
                select.className = 'campo-operacao mt-1 w-full rounded-lg border-slate-300 dark:bg-zinc-800';
                tipos.forEach((tipo) => {
                    const option = document.createElement('option');
                    option.value = tipo;
                    option.textContent = tipo;
                    select.appendChild(option);
                });
                select.value = 'SG';
                label.appendChild(select);
                bloco.appendChild(label);
                operacao.remove();
            }

            const labelMotivo = document.createElement('label');
            labelMotivo.className = 'campo-motivo text-xs sm:col-span-6';
            labelMotivo.hidden = true;
            labelMotivo.textContent = 'Motivo de isenção (obrigatório para IVA 0%)';
            const selectMotivo = document.createElement('select');
            selectMotivo.name = 'linhas[' + indice + '][motivo_isencao]';
            selectMotivo.className = 'mt-1 w-full rounded-lg border-slate-300 dark:bg-zinc-800';
            const vazio = document.createElement('option');
            vazio.value = '';
            vazio.textContent = 'Selecionar motivo';
            selectMotivo.appendChild(vazio);
            Object.entries(motivos).forEach(([codigo, valor]) => {
                const option = document.createElement('option');
                option.value = codigo;
                option.textContent = codigo + ' — ' + (typeof valor === 'string' ? valor : (valor.mencao || codigo));
                selectMotivo.appendChild(option);
            });
            labelMotivo.appendChild(selectMotivo);
            bloco.appendChild(labelMotivo);

            const remover = document.createElement('button');
            remover.type = 'button';
            remover.dataset.acao = 'remover-linha-orcamento';
            remover.className = 'text-left text-sm text-red-600 sm:col-span-12';
            remover.textContent = 'Remover linha';
            bloco.appendChild(remover);

            taxa.addEventListener('change', () => sincronizarMotivo(bloco));
            sincronizarMotivo(bloco);
            lista.appendChild(bloco);
            indice++;
        });
    });
}
inicializarFormulariosOrcamento();


function inicializarFormularioNota() {
    document.querySelectorAll('[data-faturacao-nota]').forEach((raiz) => {
        const formulario = raiz.querySelector('[data-nota-form]');
        const lista = raiz.querySelector('[data-nota-linhas]');
        const botaoAdicionar = raiz.querySelector('[data-acao="adicionar-linha-nota"]');
        if (!formulario || !lista) return;

        const credito = raiz.dataset.credito === 'true';
        const comTaxa = raiz.dataset.comTaxa === 'true';
        let indice = [...lista.querySelectorAll('[data-nota-linha]')]
            .reduce((maior, linha) => Math.max(maior, Number(linha.dataset.indice) || 0), -1) + 1;

        const formatar = (valor) => (Number(valor) || 0).toLocaleString('pt-PT', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }) + ' AOA';

        const atualizarTotais = () => {
            let subtotal = 0;
            let iva = 0;
            lista.querySelectorAll('[data-nota-linha]').forEach((linha) => {
                const quantidade = Number(linha.querySelector('[name$="[quantidade]"]')?.value) || 0;
                const preco = Number(linha.querySelector('[name$="[preco_unitario]"]')?.value) || 0;
                const taxa = Number(linha.querySelector('[name$="[taxa_iva]"]')?.value) || 0;
                const base = quantidade * preco;
                subtotal += base;
                iva += base * (taxa / 100);
            });
            const campoSubtotal = raiz.querySelector('[data-total-subtotal]');
            const campoIva = raiz.querySelector('[data-total-iva]');
            const campoTotal = raiz.querySelector('[data-total-geral]');
            if (campoSubtotal) campoSubtotal.textContent = formatar(subtotal);
            if (campoIva) campoIva.textContent = formatar(iva);
            if (campoTotal) campoTotal.textContent = formatar(subtotal + (comTaxa ? iva : 0));
        };

        const criarCampo = (tipo, nome, valor, placeholder, classe, atributos = {}) => {
            const campo = document.createElement('input');
            campo.type = tipo;
            campo.name = 'linhas[' + indice + '][' + nome + ']';
            campo.value = valor;
            campo.placeholder = placeholder;
            campo.className = classe;
            Object.entries(atributos).forEach(([chave, atributo]) => {
                campo.setAttribute(chave, String(atributo));
            });
            return campo;
        };

        const adicionarLinha = () => {
            if (credito || lista.querySelectorAll('[data-nota-linha]').length >= 100) return;
            const linha = document.createElement('div');
            linha.className = 'grid grid-cols-12 gap-2 rounded-md border border-slate-200 p-2';
            linha.dataset.notaLinha = '';
            linha.dataset.indice = String(indice);

            const campoProduto = credito
                ? criarCampo('hidden', 'produto_id', '', '', '')
                : raiz.querySelector('template[data-nota-produtos-template]')?.content.querySelector('select')?.cloneNode(true);
            if (!campoProduto) return;
            if (!credito) {
                campoProduto.name = 'linhas[' + indice + '][produto_id]';
                campoProduto.required = true;
            }

            linha.append(
                criarCampo('text', 'descricao', '', 'Descrição', 'col-span-12 sm:col-span-5 rounded-md border border-slate-300 px-2 py-1.5 text-sm', { required: true }),
                ...(!credito ? [criarCampo('date', 'tax_point_date', '', 'Data do facto tributário', 'col-span-12 sm:col-span-4 rounded-md border border-slate-300 px-2 py-1.5 text-sm', { required: true })] : []),
                criarCampo('number', 'quantidade', '1', 'Qtd', 'col-span-4 sm:col-span-2 rounded-md border border-slate-300 px-2 py-1.5 text-sm', { required: true, min: '0.001', step: '0.001' }),
                criarCampo('number', 'preco_unitario', '0', 'Preço', 'col-span-4 sm:col-span-2 rounded-md border border-slate-300 px-2 py-1.5 text-sm', { required: true, min: '0', step: '0.01' }),
                campoProduto,
                criarCampo('hidden', 'motivo_isencao', '', '', '')
            );

            if (comTaxa) {
                linha.insertBefore(
                    criarCampo('number', 'taxa_iva', '0', 'IVA %', 'col-span-3 sm:col-span-2 rounded-md border border-slate-300 px-2 py-1.5 text-sm', { min: '0', max: '100', step: '0.01' }),
                    linha.children[3]
                );
            }

            const remover = document.createElement('button');
            remover.type = 'button';
            remover.dataset.acao = 'remover-linha-nota';
            remover.className = 'col-span-1 text-red-500 hover:text-red-700';
            remover.title = 'Remover';
            remover.textContent = '✕';
            linha.appendChild(remover);
            lista.appendChild(linha);
            indice++;
            atualizarTotais();
        };

        botaoAdicionar?.addEventListener('click', adicionarLinha);

        raiz.addEventListener('click', (evento) => {
            if (!(evento.target instanceof Element)) return;
            const remover = evento.target.closest('[data-acao="remover-linha-nota"]');
            if (!remover || !raiz.contains(remover)) return;
            remover.closest('[data-nota-linha]')?.remove();
            atualizarTotais();
        });

        raiz.addEventListener('input', (evento) => {
            if (evento.target instanceof HTMLInputElement && evento.target.closest('[data-nota-linha]')) {
                atualizarTotais();
            }
        });

        // Os valores finais são sempre calculados no servidor.
        atualizarTotais();
    });
}

inicializarFormularioNota();


function inicializarFormularioFatura() {
    document.querySelectorAll('[data-faturacao-fatura]').forEach((raiz) => {
        const formulario = raiz.querySelector('[data-fatura-form]');
        const lista = raiz.querySelector('[data-fatura-linhas]');
        const modelo = raiz.querySelector('template[data-fatura-template]');
        const botaoAdicionar = raiz.querySelector('[data-acao="adicionar-linha-fatura"]');
        if (!formulario || !lista || !modelo || !botaoAdicionar) return;

        const taxaPadrao = Number(raiz.dataset.taxaPadrao) || 0;
        const aceitaIsencao = raiz.dataset.aceitaIsencao === 'true';
        let indice = [...lista.querySelectorAll('[data-fatura-linha]')]
            .reduce((maior, linha) => Math.max(maior, Number(linha.dataset.indice) || 0), -1) + 1;

        const formatar = (valor) => (Number(valor) || 0).toLocaleString('pt-PT', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }) + ' AOA';

        const campo = (linha, nome) => linha.querySelector('[name$="[' + nome + ']"]');
        const sincronizarMotivo = (linha) => {
            const taxa = campo(linha, 'taxa_iva');
            const grupo = linha.querySelector('[data-fatura-motivo]');
            const select = grupo?.querySelector('select');
            if (!taxa || !grupo || !select) return;

            const isento = Number(taxa.value) === 0;
            grupo.hidden = !isento;
            select.disabled = !isento;
            select.required = isento && aceitaIsencao;
            if (!isento) select.value = '';
        };

        const atualizarTotais = () => {
            let subtotal = 0;
            let descontos = 0;
            let iva = 0;

            lista.querySelectorAll('[data-fatura-linha]').forEach((linha) => {
                const quantidade = Number(campo(linha, 'quantidade')?.value) || 0;
                const precoFinal = Number(campo(linha, 'preco_unitario')?.value) || 0;
                const valorBase = campo(linha, 'preco_unitario_base')?.value;
                const precoBase = valorBase === '' || valorBase === null || valorBase === undefined
                    ? precoFinal
                    : (Number(valorBase) || 0);
                const taxa = Number(campo(linha, 'taxa_iva')?.value) || 0;
                const base = quantidade * precoFinal;

                subtotal += base;
                descontos += Math.max(0, precoBase - precoFinal) * quantidade;
                iva += base * (taxa / 100);
                sincronizarMotivo(linha);
            });

            const totalSubtotal = raiz.querySelector('[data-fatura-total-subtotal]');
            const totalDescontos = raiz.querySelector('[data-fatura-total-descontos]');
            const totalIva = raiz.querySelector('[data-fatura-total-iva]');
            const totalGeral = raiz.querySelector('[data-fatura-total-geral]');
            if (totalSubtotal) totalSubtotal.textContent = formatar(subtotal);
            if (totalDescontos) totalDescontos.textContent = formatar(descontos);
            if (totalIva) totalIva.textContent = formatar(iva);
            if (totalGeral) totalGeral.textContent = formatar(subtotal + iva);

            const submeter = formulario.querySelector('[data-fatura-submeter]');
            if (submeter) submeter.disabled = lista.querySelectorAll('[data-fatura-linha]').length === 0;
        };

        const adicionarLinha = () => {
            if (lista.querySelectorAll('[data-fatura-linha]').length >= 100) return;
            const fragmento = modelo.content.cloneNode(true);
            const linha = fragmento.querySelector('[data-fatura-linha]');
            if (!linha) return;

            linha.dataset.indice = String(indice);
            linha.querySelectorAll('[name]').forEach((elemento) => {
                elemento.name = elemento.name.replaceAll('__INDICE__', String(indice));
            });

            const taxa = campo(linha, 'taxa_iva');
            if (taxa) taxa.value = String(taxaPadrao);
            const operacao = campo(linha, 'operation_type');
            if (operacao) operacao.value = 'SG';

            lista.appendChild(fragmento);
            indice++;
            atualizarTotais();
        };

        botaoAdicionar.addEventListener('click', adicionarLinha);

        raiz.addEventListener('click', (evento) => {
            if (!(evento.target instanceof Element)) return;
            const remover = evento.target.closest('[data-acao="remover-linha-fatura"]');
            if (!remover || !raiz.contains(remover)) return;
            remover.closest('[data-fatura-linha]')?.remove();
            atualizarTotais();
        });

        raiz.addEventListener('input', (evento) => {
            if (evento.target instanceof HTMLInputElement && evento.target.closest('[data-fatura-linha]')) {
                atualizarTotais();
            }
        });

        raiz.addEventListener('change', (evento) => {
            if (evento.target instanceof HTMLSelectElement || evento.target instanceof HTMLInputElement) {
                if (evento.target.closest('[data-fatura-linha]')) atualizarTotais();
            }
        });

        // A pré-visualização não substitui os cálculos e validações fiscais do servidor.
        atualizarTotais();
    });
}

inicializarFormularioFatura();


function inicializarFormularioCliente() {
    document.querySelectorAll('[data-faturacao-clientes]').forEach((raiz) => {
        const botao = raiz.querySelector('[data-acao="alternar-formulario-cliente"]');
        const formulario = raiz.querySelector('#formulario-novo-cliente');
        const rotulo = raiz.querySelector('[data-rotulo-formulario-cliente]');
        if (!botao || !formulario || !rotulo) return;

        const definirAberto = (aberto) => {
            formulario.hidden = !aberto;
            botao.setAttribute('aria-expanded', String(aberto));
            rotulo.textContent = aberto ? '− Fechar' : '+ Novo cliente';
        };

        botao.addEventListener('click', () => definirAberto(formulario.hidden));
    });
}

inicializarFormularioCliente();


function inicializarFormularioCompra() {
    document.querySelectorAll('[data-form-compra]').forEach((formulario) => {
        formulario.addEventListener('change', (evento) => {
            const checkbox = evento.target;
            if (!(checkbox instanceof HTMLInputElement) || !checkbox.matches('[data-linha-toggle]')) return;

            const linha = checkbox.closest('[data-compra-linha]');
            if (!linha) return;

            linha.querySelectorAll('input:not([type="checkbox"])').forEach((campo) => {
                campo.disabled = !checkbox.checked;
            });
        });

        // Mantém os campos não selecionados fora do envio, inclusive após repor o formulário.
        formulario.querySelectorAll('[data-linha-toggle]').forEach((checkbox) => {
            const linha = checkbox.closest('[data-compra-linha]');
            if (!linha) return;
            linha.querySelectorAll('input:not([type="checkbox"])').forEach((campo) => {
                campo.disabled = !checkbox.checked;
            });
        });
    });
}

function inicializarConfirmacoesFaturacao() {
    document.addEventListener('submit', (evento) => {
        if (!(evento.target instanceof HTMLFormElement)) return;
        const mensagem = evento.target.dataset.confirmacao || evento.target.dataset.confirmar;
        if (mensagem && !window.confirm(mensagem)) evento.preventDefault();
    }, true);

    document.addEventListener('click', (evento) => {
        if (!(evento.target instanceof Element)) return;
        const botao = evento.target.closest('button[data-confirmacao]');
        if (!botao) return;

        const mensagem = botao.dataset.confirmacao;
        if (mensagem && !window.confirm(mensagem)) {
            evento.preventDefault();
            evento.stopImmediatePropagation();
        }
    }, true);
}

inicializarFormularioCompra();
inicializarConfirmacoesFaturacao();


function inicializarLinhasTransferenciaArmazem() {
    document.querySelectorAll('[data-armazem-transferencia]').forEach((raiz) => {
        const lista = raiz.querySelector('[data-armazem-linhas]');
        const modelo = raiz.querySelector('template[data-armazem-linha-template]');
        const adicionar = raiz.querySelector('[data-armazem-adicionar-linha]');
        if (!lista || !modelo || !adicionar) return;

        const indices = [...lista.querySelectorAll('[name^="linhas["]')].map((campo) => {
            const correspondencia = campo.name.match(/^linhas\[(\d+)\]/);
            return correspondencia ? Number(correspondencia[1]) : -1;
        });
        let indice = Math.max(-1, ...indices) + 1;

        adicionar.addEventListener('click', () => {
            const fragmento = modelo.content.cloneNode(true);
            const linha = fragmento.querySelector('[data-armazem-linha]');
            const produto = linha?.querySelector('[data-armazem-produto]');
            const quantidade = linha?.querySelector('[data-armazem-quantidade]');
            if (!(linha instanceof HTMLElement)
                || !(produto instanceof HTMLSelectElement)
                || !(quantidade instanceof HTMLInputElement)) return;

            produto.name = `linhas[${indice}][produto_id]`;
            quantidade.name = `linhas[${indice}][quantidade]`;
            lista.appendChild(fragmento);
            indice++;
        });

        lista.addEventListener('click', (evento) => {
            if (!(evento.target instanceof Element)) return;
            const remover = evento.target.closest('[data-armazem-remover-linha]');
            if (!remover) return;
            remover.closest('[data-armazem-linha]')?.remove();
        });
    });
}

inicializarLinhasTransferenciaArmazem();


function inicializarColecoesAtelier() {
    document.querySelectorAll('[data-atelier-colecao]').forEach((raiz) => {
        const lista = raiz.querySelector('[data-atelier-lista]');
        const modelo = raiz.querySelector('template[data-atelier-template]');
        const adicionar = raiz.querySelector('[data-atelier-adicionar]');
        if (!lista || !modelo || !adicionar) return;

        const indices = [...lista.querySelectorAll('[name]')].map((campo) => {
            const correspondencia = campo.name.match(/\[(\d+)\]/);
            return correspondencia ? Number(correspondencia[1]) : -1;
        });
        let indice = Math.max(-1, ...indices) + 1;

        adicionar.addEventListener('click', () => {
            const fragmento = modelo.content.cloneNode(true);
            fragmento.querySelectorAll('[name]').forEach((campo) => {
                campo.name = campo.name.replaceAll('__INDICE__', String(indice));
            });
            lista.appendChild(fragmento);
            indice++;
        });

        lista.addEventListener('click', (evento) => {
            if (!(evento.target instanceof Element)) return;
            const remover = evento.target.closest('[data-atelier-remover]');
            if (remover) remover.closest('[data-atelier-linha]')?.remove();
        });
    });
}

function inicializarFiltroPortfolioAtelier() {
    document.querySelectorAll('[data-atelier-portfolio]').forEach((raiz) => {
        raiz.addEventListener('click', (evento) => {
            if (!(evento.target instanceof Element)) return;
            const botao = evento.target.closest('[data-atelier-filtro]');
            if (!botao || !raiz.contains(botao)) return;

            const categoria = botao.dataset.atelierFiltro;
            raiz.querySelectorAll('[data-atelier-filtro]').forEach((item) => {
                const ativo = item === botao;
                item.setAttribute('aria-pressed', String(ativo));
                item.classList.toggle('bg-slate-800', ativo);
                item.classList.toggle('text-white', ativo);
                item.classList.toggle('border', !ativo);
                item.classList.toggle('border-slate-300', !ativo);
                item.classList.toggle('bg-white', !ativo);
                item.classList.toggle('text-slate-600', !ativo);
            });
            raiz.querySelectorAll('[data-atelier-item]').forEach((item) => {
                item.classList.toggle('hidden', categoria !== 'todas' && item.dataset.atelierItem !== categoria);
            });
        });
    });
}

document.addEventListener('change', (evento) => {
    if (!(evento.target instanceof Element)) return;
    const campo = evento.target.closest('[data-submeter-ao-alterar]');
    if (campo instanceof HTMLSelectElement) campo.form?.requestSubmit();
});

document.addEventListener('click', (evento) => {
    if (!(evento.target instanceof Element)) return;
    const campo = evento.target.closest('[data-selecionar-ao-clicar]');
    if (campo instanceof HTMLInputElement) campo.select();
});

inicializarColecoesAtelier();
inicializarFiltroPortfolioAtelier();


function inicializarInteracoesEstudioMusica() {
    document.querySelectorAll('[data-estudio-cobranca]').forEach((raiz) => {
        const opcoes = [...raiz.querySelectorAll('[data-estudio-tipo-cobranca]')];
        const campoPacote = raiz.querySelector('[data-estudio-campo-pacote]');
        if (!campoPacote || opcoes.length === 0) return;

        const sincronizar = () => {
            const pacote = opcoes.some((opcao) => opcao.checked && opcao.value === 'pacote');
            campoPacote.hidden = !pacote;
        };

        opcoes.forEach((opcao) => opcao.addEventListener('change', sincronizar));
        sincronizar();
    });

    document.querySelectorAll('[data-estudio-form-toggle]').forEach((raiz) => {
        const botao = raiz.querySelector('[data-estudio-form-alternar]');
        const formulario = raiz.querySelector('[data-estudio-formulario]');
        if (!botao || !formulario) return;

        const definirAberto = (aberto) => {
            formulario.hidden = !aberto;
            botao.setAttribute('aria-expanded', String(aberto));
        };

        definirAberto(raiz.dataset.estudioFormInicial === 'true');
        botao.addEventListener('click', () => definirAberto(formulario.hidden));
    });

    document.querySelectorAll('[data-estudio-versao]').forEach((raiz) => {
        const audio = raiz.querySelector('[data-estudio-audio]');
        const tempo = raiz.querySelector('[data-estudio-tempo]');
        if (!(audio instanceof HTMLAudioElement) || !(tempo instanceof HTMLInputElement)) return;

        audio.addEventListener('timeupdate', () => {
            tempo.value = String(Math.floor(audio.currentTime));
        });
    });
}

inicializarInteracoesEstudioMusica();


function inicializarInteracoesSubscricoes() {
    document.querySelectorAll('[data-subscricao-pagamento]').forEach((raiz) => {
        const segundos = Number(raiz.dataset.atualizarSegundos || 0);
        if (segundos > 0) {
            window.setTimeout(() => window.location.reload(), segundos * 1000);
        }

        raiz.addEventListener('click', async (evento) => {
            if (!(evento.target instanceof Element)) return;
            const botao = evento.target.closest('[data-subscricao-copiar]');
            if (!botao || !raiz.contains(botao)) return;

            const valor = botao.dataset.subscricaoCopiar || '';
            const estado = botao.nextElementSibling;
            if (!valor) return;

            try {
                await navigator.clipboard.writeText(valor);
                if (estado instanceof HTMLElement) {
                    estado.hidden = false;
                    estado.textContent = 'copiado';
                }
            } catch {
                if (estado instanceof HTMLElement) {
                    estado.hidden = false;
                    estado.textContent = 'Cópia indisponível neste navegador';
                }
            }
        });
    });
}

inicializarInteracoesSubscricoes();
