# Consolidação do Core — alterações propostas (2026-12-04)

Base de implementação: 1d3eb30ffce827e79f45b9c5037d8165beebdd2d.

## Âmbito desta alteração

- Centralizar no model User as regras para identificar um superadministrador global e uma conta associada a uma empresa indisponível.
- Reutilizar esses predicados no Gate da plataforma, auditoria global, login e middleware de tenant.
- Revogar tokens Sanctum e sessões web dos utilizadores quando a empresa é eliminada logicamente. Restaurar a empresa não restaura as credenciais revogadas.
- Auditar alterações ao regime de IVA, taxa padrão e motivos de isenção.
- Evitar que actualizações parciais apaguem motivos de isenção não enviados.
- Remover NIF e e-mail dos logs de registo; não guardar mensagens de excepção que possam conter SQL com valores ligados.

## Fora do âmbito

Não altera a política de retenção de documentos, a configuração de multi-tenancy, as permissões dos módulos, a CSP, a API nem a integração fiscal. O script auxiliar C.sh foi removido da raiz; a evolução do CORE-06 deve continuar pelas branches e PRs versionados, sem depender de scripts locais de aplicação de alterações.

## Validação

A integração depende do CI da pull request, incluindo Pint, testes do Core e testes MySQL. Não se declara a suite executada localmente.
