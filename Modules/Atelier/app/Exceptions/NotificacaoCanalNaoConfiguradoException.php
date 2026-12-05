<?php

namespace Modules\\Atelier\\Exceptions;

/**
 * O canal existe, mas não tem configuração/credenciais para efetuar envios.
 * É uma falha operacional bloqueada: repetir o job não corrige a configuração.
 */
class NotificacaoCanalNaoConfiguradoException extends NotificacaoException {}
