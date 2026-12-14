# Módulo Armazém

Módulo de gestão de armazéns e stock por empresa. Depende do **Core** para multi-tenancy, autenticação e permissões, e da **Faturação** para o catálogo de produtos e a compatibilidade com os movimentos de stock originados por compras e documentos.

> **Estado:** existe implementação funcional de armazéns, saldos por armazém, transferências e inventários. A presença destas funcionalidades no código não significa que estejam validadas para produção. Antes da ativação, confirmar a CI do commit, os testes MySQL de concorrência, a revisão visual e a reconciliação da base de dados de destino.

## Funcionalidades

- **Armazéns:** criar, editar, ativar/desativar e definir o armazém principal da empresa.
- **Stock por armazém:** entradas, saídas e ajustes com transações, bloqueios, validação de tenant, quantidades até três casas decimais e chaves de idempotência.
- **Transferências:** rascunho, expedição, trânsito e receção; suporta receções parciais e registo de quantidades recebidas, em falta ou danificadas.
- **Inventários físicos:** snapshot do saldo, contagem por produto, submissão e aprovação/rejeição segregadas quando existem diferenças.
- **Relatórios:** consulta e exportação de saldos e gestão de níveis mínimos.
- **Permissões:** acesso, gestão, relatórios, mínimos, transferências e inventários são capacidades separadas por empresa.

## Fonte de verdade do stock

A fonte de verdade é mantida nas tabelas:

- `armazem_stock_saldos`: saldo por empresa, armazém e produto.
- `armazem_stock_movimentos`: histórico imutável de entradas, saídas e ajustes.

A tabela legada `stock_saldos` é mantida como **projeção agregada de compatibilidade**; não deve receber escritas de negócio independentes. O serviço legado `Modules\\Faturacao\\Services\\StockService` encaminha operações que ainda não indicam `armazem_id` para o armazém principal ativo e mantém a compatibilidade dos movimentos antigos. O ajuste legado representa a contagem física do armazém principal, não o total de todos os armazéns.

A migração `2026_11_16_000001_unificar_saldo_legado_com_armazens` reconcilia os saldos antes de alterar os dados: copia saldos antigos quando ainda não há saldo por armazém e interrompe a migração se detetar divergências. A migração não tem reversão destrutiva automática.

**Não remover nem contornar a reconciliação.** Executar a migração primeiro numa cópia restaurável da base de dados e investigar qualquer divergência antes do deploy.

## Regras de integridade

- Empresa, armazém e produto têm de pertencer ao mesmo tenant.
- O armazém tem de estar ativo e o produto tem de estar ativo e configurado para controlar stock.
- O stock não pode ficar negativo.
- Quantidades são tratadas em milésimos inteiros; não converter para `float`.
- Movimentos repetidos com a mesma chave idempotente e os mesmos dados não duplicam o saldo; reutilizar a chave para outra operação é recusado.
- Durante uma contagem ou aprovação de inventário, os movimentos dos produtos abrangidos ficam bloqueados.
- Uma transferência só pode ligar armazéns diferentes da mesma empresa.
- Uma receção parcial credita apenas a quantidade efetivamente recebida. Faltas e danos ficam registados, não entram no saldo do destino.
- Uma divergência de inventário não altera o saldo até à aprovação por utilizador diferente de quem abriu, submeteu ou contou a sessão.

## Rotas web

As rotas são agrupadas sob `/armazem` e exigem autenticação, tenant e subscrição ativa.

| Área | Rotas principais |
|---|---|
| Armazéns | `/armazem` |
| Relatórios | `/armazem/relatorios/stock` e `/armazem/relatorios/stock/exportar` |
| Stock mínimo | `/armazem/stock/minimos` |
| Inventários | `/armazem/inventarios` |
| Transferências | `/armazem/transferencias` |

As rotas aplicam permissões `armazem.*` no servidor. Não assumir que esconder um botão na interface substitui a autorização.

## Estrutura principal

- `app/Models/`: armazéns, saldos, movimentos, transferências e inventários.
- `app/Services/ArmazemStockService.php`: operações de stock por armazém.
- `app/Services/ArmazemTransferenciaService.php`: ciclo de vida e receção de transferências.
- `app/Services/ArmazemInventarioService.php`: contagem, submissão, aprovação e rejeição.
- `app/Http/Controllers/`: interface web, relatórios e exportação.
- `database/migrations/`: estrutura, auditoria e migração/reconciliação dos saldos.

## Verificações antes de produção

1. Executar CI no commit que será implantado e confirmar os testes SQLite e MySQL aplicáveis.
2. Validar concorrência, idempotência e isolamento entre empresas.
3. Ensaiar a migração de reconciliação numa cópia anonimizada/restaurável da base de dados.
4. Confirmar que a soma dos saldos por armazém coincide com a projeção agregada legada.
5. Rever visualmente as operações em desktop e telemóvel.
6. Confirmar permissões provisionadas para empresas existentes com `php artisan core:provisionar-servicos`.
7. Preparar backup e plano de recuperação antes do deploy.

## Documentação relacionada

- [Plano de evolução e histórico das decisões multi-armazém](docs/PLANO-STOCK-MULTIARMAZEM.md)
- [README geral do projeto](../../README.md)
- [Core](../Core/README.md)
- [Faturação](../Faturacao/README.md)
