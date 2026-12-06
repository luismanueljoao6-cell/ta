# Matriz de autorização (gerada)

Gerada por `APP_ENV=testing php artisan core:autorizacao-matriz --formato=md`. Mostra só a verificação
declarada **na rota**; autorização feita dentro do controlador não aparece. Classes: `permissao`
(`permission:`/`can:`), `papel` (`papel:`), `papel-negativo` (`papel.nao:`), `nenhuma`.

## Resumo por módulo

| Módulo | permissão | papel | papel negativo | nenhuma | total |
|---|---:|---:|---:|---:|---:|
| api | 0 | 0 | 0 | 1 | 1 |
| armazem | 21 | 0 | 0 | 0 | 21 |
| atelier | 32 | 0 | 0 | 0 | 32 |
| core | 0 | 2 | 0 | 19 | 21 |
| estudiomusica | 36 | 0 | 0 | 0 | 36 |
| faturacao | 54 | 0 | 0 | 0 | 54 |
| subscricoes | 0 | 0 | 0 | 4 | 4 |

## Rotas

| Módulo | Método | URI | Nome | Proteção | Detalhe |
|---|---|---|---|---|---|
| api | GET | `api/core/empresa` | `api.core.empresa` | nenhuma | — |
| armazem | GET | `armazem` | `armazem.index` | permissao | `permission:armazem.ver` |
| armazem | POST | `armazem` | `armazem.store` | permissao | `permission:armazem.gerir` |
| armazem | GET | `armazem/inventarios` | `armazem.inventarios.index` | permissao | `permission:armazem.inventarios.ver` |
| armazem | POST | `armazem/inventarios` | `armazem.inventarios.store` | permissao | `permission:armazem.inventarios.criar` |
| armazem | POST | `armazem/inventarios/{inventario}/aprovar` | `armazem.inventarios.aprovar` | permissao | `permission:armazem.inventarios.aprovar` |
| armazem | POST | `armazem/inventarios/{inventario}/cancelar` | `armazem.inventarios.cancelar` | permissao | `permission:armazem.inventarios.cancelar` |
| armazem | POST | `armazem/inventarios/{inventario}/concluir` | `armazem.inventarios.concluir` | permissao | `permission:armazem.inventarios.concluir` |
| armazem | POST | `armazem/inventarios/{inventario}/linhas/{linha}/contagem` | `armazem.inventarios.contar` | permissao | `permission:armazem.inventarios.contar` |
| armazem | POST | `armazem/inventarios/{inventario}/rejeitar` | `armazem.inventarios.rejeitar` | permissao | `permission:armazem.inventarios.rejeitar` |
| armazem | GET | `armazem/relatorios/stock` | `armazem.relatorios.stock` | permissao | `permission:armazem.stock.relatorios.ver` |
| armazem | GET | `armazem/relatorios/stock/exportar` | `armazem.relatorios.stock.exportar` | permissao | `permission:armazem.stock.relatorios.ver` |
| armazem | POST | `armazem/stock/minimos` | `armazem.stock.minimos.guardar` | permissao | `permission:armazem.stock.minimos.gerir` |
| armazem | GET | `armazem/transferencias` | `armazem.transferencias.index` | permissao | `permission:armazem.transferencias.ver` |
| armazem | POST | `armazem/transferencias` | `armazem.transferencias.store` | permissao | `permission:armazem.transferencias.criar` |
| armazem | POST | `armazem/transferencias/{transferencia}/cancelar` | `armazem.transferencias.cancelar` | permissao | `permission:armazem.transferencias.cancelar` |
| armazem | POST | `armazem/transferencias/{transferencia}/expedir` | `armazem.transferencias.expedir` | permissao | `permission:armazem.transferencias.expedir` |
| armazem | POST | `armazem/transferencias/{transferencia}/receber` | `armazem.transferencias.receber` | permissao | `permission:armazem.transferencias.receber` |
| armazem | POST | `armazem/transferencias/{transferencia}/rececao-parcial` | `armazem.transferencias.recepcao-parcial` | permissao | `permission:armazem.transferencias.receber` |
| armazem | PUT | `armazem/{armazem}` | `armazem.update` | permissao | `permission:armazem.gerir` |
| armazem | PATCH | `armazem/{armazem}/estado` | `armazem.estado` | permissao | `permission:armazem.gerir` |
| armazem | POST | `armazem/{armazem}/principal` | `armazem.principal` | permissao | `permission:armazem.gerir` |
| atelier | GET | `atelier/campanhas` | `atelier.campanhas.index` | permissao | `permission:atelier.campanhas.gerir` |
| atelier | POST | `atelier/campanhas` | `atelier.campanhas.guardar` | permissao | `permission:atelier.campanhas.gerir` |
| atelier | GET | `atelier/campanhas/criar` | `atelier.campanhas.criar` | permissao | `permission:atelier.campanhas.gerir` |
| atelier | GET | `atelier/campanhas/{campanha}` | `atelier.campanhas.mostrar` | permissao | `permission:atelier.campanhas.gerir` |
| atelier | POST | `atelier/campanhas/{campanha}/enviar` | `atelier.campanhas.enviar-agora` | permissao | `permission:atelier.campanhas.gerir` |
| atelier | GET | `atelier/clientes/{cliente}/crm` | `atelier.crm.editar` | permissao | `permission:atelier.crm.gerir` |
| atelier | PUT | `atelier/clientes/{cliente}/crm` | `atelier.crm.atualizar` | permissao | `permission:atelier.crm.gerir` |
| atelier | GET | `atelier/clientes/{cliente}/medidas` | `atelier.medidas.historico` | permissao | `permission:atelier.medidas.ver` |
| atelier | GET | `atelier/clientes/{cliente}/medidas/criar` | `atelier.medidas.criar` | permissao | `permission:atelier.medidas.gerir` |
| atelier | GET | `atelier/equipa` | `atelier.equipa.index` | permissao | `permission:atelier.equipa.gerir` |
| atelier | POST | `atelier/equipa/atribuir` | `atelier.equipa.atribuir` | permissao | `permission:atelier.equipa.gerir` |
| atelier | POST | `atelier/equipa/remover` | `atelier.equipa.remover` | permissao | `permission:atelier.equipa.gerir` |
| atelier | POST | `atelier/medidas` | `atelier.medidas.guardar` | permissao | `permission:atelier.medidas.gerir` |
| atelier | GET | `atelier/orcamentos` | `atelier.orcamentos.index` | permissao | `permission:atelier.orcamentos.gerir` |
| atelier | PUT | `atelier/orcamentos/{pedidoOrcamento}` | `atelier.orcamentos.atualizar-estado` | permissao | `permission:atelier.orcamentos.gerir` |
| atelier | GET | `atelier/pedidos` | `atelier.pedidos.index` | permissao | `permission:atelier.pedidos.ver` |
| atelier | POST | `atelier/pedidos` | `atelier.pedidos.guardar` | permissao | `permission:atelier.pedidos.gerir` |
| atelier | GET | `atelier/pedidos/criar` | `atelier.pedidos.criar` | permissao | `permission:atelier.pedidos.gerir` |
| atelier | GET | `atelier/pedidos/fotos/{foto}` | `atelier.pedidos.foto` | permissao | `permission:atelier.pedidos.fotos.ver` |
| atelier | GET | `atelier/pedidos/{pedido}` | `atelier.pedidos.mostrar` | permissao | `permission:atelier.pedidos.ver` |
| atelier | PUT | `atelier/pedidos/{pedido}` | `atelier.pedidos.atualizar` | permissao | `permission:atelier.pedidos.gerir` |
| atelier | POST | `atelier/pedidos/{pedido}/estado` | `atelier.pedidos.avancar-estado` | permissao | `permission:atelier.pedidos.estado` |
| atelier | POST | `atelier/pedidos/{pedido}/fatura-final` | `atelier.pedidos.gerar-fatura-final` | permissao | `permission:atelier.pedidos.financeiro` |
| atelier | POST | `atelier/pedidos/{pedido}/pagamento-final` | `atelier.pedidos.registar-pagamento-final` | permissao | `permission:atelier.pedidos.financeiro` |
| atelier | POST | `atelier/pedidos/{pedido}/provas` | `atelier.provas.guardar` | permissao | `permission:atelier.provas.gerir` |
| atelier | POST | `atelier/pedidos/{pedido}/sinal` | `atelier.pedidos.registar-sinal` | permissao | `permission:atelier.pedidos.financeiro` |
| atelier | GET | `atelier/perfil` | `atelier.perfil.editar` | permissao | `permission:atelier.perfil.gerir` |
| atelier | PUT | `atelier/perfil` | `atelier.perfil.atualizar` | permissao | `permission:atelier.perfil.gerir` |
| atelier | GET | `atelier/portfolio` | `atelier.portfolio.index` | permissao | `permission:atelier.portfolio.gerir` |
| atelier | POST | `atelier/portfolio` | `atelier.portfolio.guardar` | permissao | `permission:atelier.portfolio.gerir` |
| atelier | DELETE | `atelier/portfolio/{portfolioItem}` | `atelier.portfolio.destruir` | permissao | `permission:atelier.portfolio.gerir` |
| atelier | PUT | `atelier/provas/{prova}` | `atelier.provas.atualizar-estado` | permissao | `permission:atelier.provas.gerir` |
| core | GET | `conta/seguranca` | `core.seguranca.index` | nenhuma | — |
| core | POST | `conta/seguranca/dois-fatores` | `core.seguranca.2fa.iniciar` | nenhuma | — |
| core | POST | `conta/seguranca/dois-fatores/codigos` | `core.seguranca.2fa.codigos` | nenhuma | — |
| core | POST | `conta/seguranca/dois-fatores/confirmar` | `core.seguranca.2fa.confirmar` | nenhuma | — |
| core | POST | `conta/seguranca/dois-fatores/desativar` | `core.seguranca.2fa.desativar` | nenhuma | — |
| core | PUT | `conta/seguranca/palavra-passe` | `core.seguranca.palavra-passe` | nenhuma | — |
| core | POST | `conta/seguranca/sessoes/terminar` | `core.seguranca.sessoes.terminar` | nenhuma | — |
| core | PUT | `empresas/{empresa}` | `core.empresa.atualizar` | nenhuma | — |
| core | GET | `empresas/{empresa}/definicoes` | `core.empresa.editar` | nenhuma | — |
| core | POST | `logout` | `core.logout` | nenhuma | — |
| core | GET | `painel` | `core.painel` | nenhuma | — |
| core | GET | `servicos` | `core.servicos.index` | papel | `papel:Administrador` |
| core | PUT | `servicos` | `core.servicos.atualizar` | papel | `papel:Administrador` |
| core | GET | `subscricao/expirada` | `core.subscricao.expirada` | nenhuma | — |
| core | GET | `utilizadores` | `core.utilizadores.index` | nenhuma | — |
| core | POST | `utilizadores` | `core.utilizadores.store` | nenhuma | — |
| core | POST | `utilizadores/convites/{convite}/revogar` | `core.convites.revogar` | nenhuma | — |
| core | POST | `utilizadores/{utilizador}/alternar-ativo` | `core.utilizadores.alternar-ativo` | nenhuma | — |
| core | GET | `verificar-email` | `verification.notice` | nenhuma | — |
| core | POST | `verificar-email/reenviar` | `verification.send` | nenhuma | — |
| core | GET | `verificar-email/{id}/{hash}` | `verification.verify` | nenhuma | — |
| estudiomusica | PUT | `estudiomusica/clientes/{cliente}/perfil-artista` | `estudiomusica.clientes.perfil-artista` | permissao | `permission:estudiomusica.gerir-projetos` |
| estudiomusica | GET | `estudiomusica/equipa` | `estudiomusica.equipa.index` | permissao | `permission:estudiomusica.gerir-equipa` |
| estudiomusica | POST | `estudiomusica/equipa/atribuir` | `estudiomusica.equipa.atribuir` | permissao | `permission:estudiomusica.gerir-equipa` |
| estudiomusica | POST | `estudiomusica/equipa/remover` | `estudiomusica.equipa.remover` | permissao | `permission:estudiomusica.gerir-equipa` |
| estudiomusica | PUT | `estudiomusica/faixas/{faixa}/estado` | `estudiomusica.faixas.estado` | permissao | `permission:estudiomusica.atualizar-estado-projeto` |
| estudiomusica | POST | `estudiomusica/faixas/{faixa}/versoes` | `estudiomusica.faixas.versoes.store` | permissao | `permission:estudiomusica.upload-audio` |
| estudiomusica | GET | `estudiomusica/projetos` | `estudiomusica.projetos.index` | permissao | `permission:estudiomusica.gerir-salas\|estudiomusica.gerir-projetos\|estudiomusica.atualizar-estado-projeto\|estudiomusica.emitir-cobranca\|estudiomusica.gerir-sessoes\|estudiomusica.checkin-checkout\|estudiomusica.upload-audio\|estudiomusica.gerir-marketing` |
| estudiomusica | POST | `estudiomusica/projetos` | `estudiomusica.projetos.store` | permissao | `permission:estudiomusica.gerir-projetos` |
| estudiomusica | GET | `estudiomusica/projetos/criar` | `estudiomusica.projetos.criar` | permissao | `permission:estudiomusica.gerir-projetos` |
| estudiomusica | GET | `estudiomusica/projetos/{projeto}` | `estudiomusica.projetos.show` | permissao | `permission:estudiomusica.gerir-salas\|estudiomusica.gerir-projetos\|estudiomusica.atualizar-estado-projeto\|estudiomusica.emitir-cobranca\|estudiomusica.gerir-sessoes\|estudiomusica.checkin-checkout\|estudiomusica.upload-audio\|estudiomusica.gerir-marketing` |
| estudiomusica | PUT | `estudiomusica/projetos/{projeto}/estado` | `estudiomusica.projetos.estado` | permissao | `permission:estudiomusica.atualizar-estado-projeto` |
| estudiomusica | POST | `estudiomusica/projetos/{projeto}/faixas` | `estudiomusica.projetos.faixas.store` | permissao | `permission:estudiomusica.gerir-projetos` |
| estudiomusica | POST | `estudiomusica/projetos/{projeto}/link-portal` | `estudiomusica.projetos.link-portal` | permissao | `permission:estudiomusica.gerir-projetos` |
| estudiomusica | PUT | `estudiomusica/projetos/{projeto}/portfolio` | `estudiomusica.projetos.portfolio` | permissao | `permission:estudiomusica.gerir-marketing` |
| estudiomusica | POST | `estudiomusica/projetos/{projeto}/recibos` | `estudiomusica.projetos.recibos` | permissao | `permission:estudiomusica.emitir-cobranca` |
| estudiomusica | POST | `estudiomusica/projetos/{projeto}/saldo-final` | `estudiomusica.projetos.saldo-final` | permissao | `permission:estudiomusica.emitir-cobranca` |
| estudiomusica | POST | `estudiomusica/projetos/{projeto}/sinal` | `estudiomusica.projetos.sinal` | permissao | `permission:estudiomusica.emitir-cobranca` |
| estudiomusica | GET | `estudiomusica/reclamacoes` | `estudiomusica.reclamacoes.index` | permissao | `permission:estudiomusica.gerir-salas\|estudiomusica.gerir-projetos\|estudiomusica.atualizar-estado-projeto\|estudiomusica.emitir-cobranca\|estudiomusica.gerir-sessoes\|estudiomusica.checkin-checkout\|estudiomusica.upload-audio\|estudiomusica.gerir-marketing` |
| estudiomusica | PUT | `estudiomusica/reclamacoes/{reclamacao}` | `estudiomusica.reclamacoes.atualizar` | permissao | `permission:estudiomusica.gerir-sessoes` |
| estudiomusica | GET | `estudiomusica/salas` | `estudiomusica.salas.index` | permissao | `permission:estudiomusica.gerir-salas\|estudiomusica.gerir-projetos\|estudiomusica.atualizar-estado-projeto\|estudiomusica.emitir-cobranca\|estudiomusica.gerir-sessoes\|estudiomusica.checkin-checkout\|estudiomusica.upload-audio\|estudiomusica.gerir-marketing` |
| estudiomusica | POST | `estudiomusica/salas` | `estudiomusica.salas.store` | permissao | `permission:estudiomusica.gerir-salas` |
| estudiomusica | PUT | `estudiomusica/salas/{sala}` | `estudiomusica.salas.update` | permissao | `permission:estudiomusica.gerir-salas` |
| estudiomusica | GET | `estudiomusica/sessoes` | `estudiomusica.sessoes.index` | permissao | `permission:estudiomusica.gerir-salas\|estudiomusica.gerir-projetos\|estudiomusica.atualizar-estado-projeto\|estudiomusica.emitir-cobranca\|estudiomusica.gerir-sessoes\|estudiomusica.checkin-checkout\|estudiomusica.upload-audio\|estudiomusica.gerir-marketing` |
| estudiomusica | POST | `estudiomusica/sessoes` | `estudiomusica.sessoes.store` | permissao | `permission:estudiomusica.gerir-sessoes` |
| estudiomusica | DELETE | `estudiomusica/sessoes/{sessao}` | `estudiomusica.sessoes.cancelar` | permissao | `permission:estudiomusica.gerir-sessoes` |
| estudiomusica | POST | `estudiomusica/sessoes/{sessao}/check-in` | `estudiomusica.sessoes.check-in` | permissao | `permission:estudiomusica.checkin-checkout` |
| estudiomusica | POST | `estudiomusica/sessoes/{sessao}/check-out` | `estudiomusica.sessoes.check-out` | permissao | `permission:estudiomusica.checkin-checkout` |
| estudiomusica | POST | `estudiomusica/sessoes/{sessao}/faturar` | `estudiomusica.sessoes.faturar` | permissao | `permission:estudiomusica.checkin-checkout` |
| estudiomusica | PUT | `estudiomusica/sessoes/{sessao}/reagendar` | `estudiomusica.sessoes.reagendar` | permissao | `permission:estudiomusica.gerir-sessoes` |
| estudiomusica | GET | `estudiomusica/solicitacoes` | `estudiomusica.solicitacoes.index` | permissao | `permission:estudiomusica.gerir-sessoes` |
| estudiomusica | POST | `estudiomusica/solicitacoes/{solicitacao}/converter` | `estudiomusica.solicitacoes.converter` | permissao | `permission:estudiomusica.gerir-sessoes` |
| estudiomusica | PUT | `estudiomusica/solicitacoes/{solicitacao}/estado` | `estudiomusica.solicitacoes.estado` | permissao | `permission:estudiomusica.gerir-sessoes` |
| estudiomusica | GET | `estudiomusica/termos` | `estudiomusica.termos.index` | permissao | `permission:estudiomusica.publicar-termos` |
| estudiomusica | POST | `estudiomusica/termos` | `estudiomusica.termos.publicar` | permissao | `permission:estudiomusica.publicar-termos` |
| estudiomusica | POST | `estudiomusica/versoes/{versao}/lembrete-aprovacao` | `estudiomusica.versoes.lembrete-aprovacao` | permissao | `permission:estudiomusica.gerir-projetos` |
| estudiomusica | GET | `estudiomusica/versoes/{versao}/reproduzir` | `estudiomusica.versoes.reproduzir` | permissao | `permission:estudiomusica.gerir-salas\|estudiomusica.gerir-projetos\|estudiomusica.atualizar-estado-projeto\|estudiomusica.emitir-cobranca\|estudiomusica.gerir-sessoes\|estudiomusica.checkin-checkout\|estudiomusica.upload-audio\|estudiomusica.gerir-marketing` |
| faturacao | GET | `faturacao` | `faturacao.painel` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | GET | `faturacao/clientes` | `faturacao.clientes.index` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | POST | `faturacao/clientes` | `faturacao.clientes.store` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | GET | `faturacao/clientes/{cliente}/conta-corrente` | `faturacao.clientes.conta-corrente` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.documentos.ver` |
| faturacao | GET | `faturacao/compras` | `faturacao.compras.index` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.compras.preparar` |
| faturacao | POST | `faturacao/compras` | `faturacao.compras.guardar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.compras.preparar` |
| faturacao | GET | `faturacao/compras/criar` | `faturacao.compras.criar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.compras.preparar` |
| faturacao | GET | `faturacao/compras/{compra}` | `faturacao.compras.mostrar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.compras.preparar` |
| faturacao | POST | `faturacao/compras/{compra}/cancelar` | `faturacao.compras.cancelar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.compras.gerir` |
| faturacao | POST | `faturacao/compras/{compra}/pagamentos` | `faturacao.compras.pagamentos.store` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.compras.gerir` |
| faturacao | POST | `faturacao/compras/{compra}/receber` | `faturacao.compras.receber` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.compras.gerir` |
| faturacao | GET | `faturacao/faturas` | `faturacao.faturas.index` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | POST | `faturacao/faturas` | `faturacao.faturas.guardar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | GET | `faturacao/faturas/criar` | `faturacao.faturas.criar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | DELETE | `faturacao/faturas/{fatura}` | `faturacao.faturas.eliminar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | GET | `faturacao/faturas/{fatura}` | `faturacao.faturas.mostrar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | PUT | `faturacao/faturas/{fatura}` | `faturacao.faturas.atualizar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | POST | `faturacao/faturas/{fatura}/anular` | `faturacao.faturas.anular` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.fiscal.gerir` |
| faturacao | POST | `faturacao/faturas/{fatura}/corrigir` | `faturacao.faturas.corrigir` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.fiscal.gerir` |
| faturacao | GET | `faturacao/faturas/{fatura}/editar` | `faturacao.faturas.editar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | POST | `faturacao/faturas/{fatura}/emitir` | `faturacao.faturas.emitir` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.documentos.emitir` |
| faturacao | GET | `faturacao/fornecedores` | `faturacao.fornecedores.index` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.compras.preparar` |
| faturacao | POST | `faturacao/fornecedores` | `faturacao.fornecedores.store` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.compras.gerir` |
| faturacao | PUT | `faturacao/fornecedores/{fornecedor}` | `faturacao.fornecedores.update` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.compras.gerir` |
| faturacao | PATCH | `faturacao/fornecedores/{fornecedor}/estado` | `faturacao.fornecedores.estado` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.compras.gerir` |
| faturacao | GET | `faturacao/notas` | `faturacao.notas.index` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.fiscal.gerir` |
| faturacao | POST | `faturacao/notas` | `faturacao.notas.guardar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.fiscal.gerir` |
| faturacao | GET | `faturacao/notas/criar` | `faturacao.notas.criar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.fiscal.gerir` |
| faturacao | DELETE | `faturacao/notas/{nota}` | `faturacao.notas.eliminar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.fiscal.gerir` |
| faturacao | GET | `faturacao/notas/{nota}` | `faturacao.notas.mostrar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.fiscal.gerir` |
| faturacao | POST | `faturacao/notas/{nota}/emitir` | `faturacao.notas.emitir` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.fiscal.gerir` |
| faturacao | GET | `faturacao/notas/{nota}/evidencias-adquirente/{evidencia}/ficheiro` | `faturacao.notas.evidencias-adquirente.ficheiro` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.fiscal.gerir` |
| faturacao | POST | `faturacao/notas/{nota}/evidencias-adquirente` | `faturacao.notas.evidencias-adquirente.store` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.fiscal.gerir` |
| faturacao | GET | `faturacao/orcamentos` | `faturacao.orcamentos.index` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | POST | `faturacao/orcamentos` | `faturacao.orcamentos.guardar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | GET | `faturacao/orcamentos/criar` | `faturacao.orcamentos.criar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | GET | `faturacao/orcamentos/{orcamento}` | `faturacao.orcamentos.mostrar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | PUT | `faturacao/orcamentos/{orcamento}` | `faturacao.orcamentos.atualizar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | POST | `faturacao/orcamentos/{orcamento}/converter` | `faturacao.orcamentos.converter` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.orcamentos.supervisionar` |
| faturacao | POST | `faturacao/orcamentos/{orcamento}/duplicar` | `faturacao.orcamentos.duplicar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | GET | `faturacao/orcamentos/{orcamento}/editar` | `faturacao.orcamentos.editar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | PATCH | `faturacao/orcamentos/{orcamento}/estado` | `faturacao.orcamentos.estado` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.orcamentos.supervisionar` |
| faturacao | GET | `faturacao/produtos` | `faturacao.produtos.index` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso` |
| faturacao | POST | `faturacao/produtos` | `faturacao.produtos.store` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.catalogo.gerir` |
| faturacao | POST | `faturacao/produtos/categorias` | `faturacao.produtos.categorias.store` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.catalogo.gerir` |
| faturacao | GET | `faturacao/recibos` | `faturacao.recibos.index` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.documentos.ver` |
| faturacao | POST | `faturacao/recibos` | `faturacao.recibos.guardar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.documentos.emitir` |
| faturacao | GET | `faturacao/recibos/criar` | `faturacao.recibos.criar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.documentos.emitir` |
| faturacao | GET | `faturacao/recibos/{recibo}` | `faturacao.recibos.mostrar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.documentos.ver` |
| faturacao | GET | `faturacao/saft` | `faturacao.saft.criar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.fiscal.gerir` |
| faturacao | POST | `faturacao/saft` | `faturacao.saft.despachar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.fiscal.gerir` |
| faturacao | GET | `faturacao/saft/{ficheiro}` | `faturacao.saft.descarregar` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.fiscal.gerir` |
| faturacao | GET | `faturacao/stock` | `faturacao.stock.index` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.stock.movimentar` |
| faturacao | POST | `faturacao/stock/movimentos` | `faturacao.stock.store` | permissao | `papel.nao:Costureira,Engenheiro permission:faturacao.acesso permission:faturacao.stock.movimentar` |
| subscricoes | GET | `planos` | `subscricoes.planos` | nenhuma | — |
| subscricoes | POST | `subscricao` | `subscricoes.iniciar` | nenhuma | — |
| subscricoes | GET | `subscricao/pagamentos/{pagamento}` | `subscricoes.pendente` | nenhuma | — |
| subscricoes | POST | `subscricao/{subscricao}/renovacao` | `subscricoes.renovacao` | nenhuma | — |

