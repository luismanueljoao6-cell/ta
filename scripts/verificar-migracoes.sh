#!/usr/bin/env bash
# Verifica as migrations da branch contra um MySQL REAL (não SQLite):
#   1. instalação limpa            4. atualização a partir da main
#   2. triggers e FKs esperados    5. (opcional) atualização com dump de dados reais
#   3. rollback das migrations novas e nova aplicação
#
# Exige duas bases MySQL descartáveis, isoladas e previamente criadas.
# Variáveis: SAAS1_ALLOW_DESTRUCTIVE_MIGRATIONS=1, SAAS1_DISPOSABLE_DB_NAME,
# SAAS1_WORKTREE_DB_NAME, SAAS1_DISPOSABLE_DB_HOST,
# SAAS1_DISPOSABLE_DB_ALLOWLIST e SAAS1_DISPOSABLE_DB_HOST_ALLOWLIST.
# As duas allowlists são listas CSV exactas, configuradas separadamente.
# Para DUMP_SQL: SAAS1_MYSQL_USER, SAAS1_MYSQL_PASSWORD e SAAS1_MYSQL_PORT.
set -euo pipefail

BASE_REF="${BASE_REF:-origin/main}"
RAIZ="$(git rev-parse --show-toplevel)"
cd "$RAIZ"

# Este script apaga e recria bases de dados. Falhar por omissão.
: "${SAAS1_ALLOW_DESTRUCTIVE_MIGRATIONS:?Define SAAS1_ALLOW_DESTRUCTIVE_MIGRATIONS=1 apenas num ambiente descartável}"
: "${SAAS1_DISPOSABLE_DB_NAME:?Indica o nome exacto da base descartável principal}"
: "${SAAS1_DISPOSABLE_DB_HOST:?Indica o host exacto autorizado para as bases descartáveis}"
: "${SAAS1_WORKTREE_DB_NAME:?Indica uma segunda base descartável, exclusiva da worktree}"
: "${SAAS1_DISPOSABLE_DB_ALLOWLIST:?Indica a allowlist CSV exacta das bases descartáveis}"
: "${SAAS1_DISPOSABLE_DB_HOST_ALLOWLIST:?Indica a allowlist CSV exacta dos hosts descartáveis}"

[ "$SAAS1_ALLOW_DESTRUCTIVE_MIGRATIONS" = "1" ] || {
  echo "Operações destrutivas bloqueadas: autorização explícita ausente."
  exit 1
}
[ "$SAAS1_DISPOSABLE_DB_NAME" != "$SAAS1_WORKTREE_DB_NAME" ] || {
  echo "A base da worktree tem de ser diferente da base principal."
  exit 1
}
em_allowlist_csv() {
  local procurado="$1"
  local lista="$2"
  local item
  local -a itens
  [[ "$lista" != *[[:space:]]* ]] || return 1
  IFS=',' read -r -a itens <<< "$lista"
  for item in "${itens[@]}"; do
    [ -n "$item" ] || return 1
    [ "$item" = "$procurado" ] && return 0
  done
  return 1
}

em_allowlist_csv "$SAAS1_DISPOSABLE_DB_NAME" "$SAAS1_DISPOSABLE_DB_ALLOWLIST" || {
  echo "A base principal não consta da allowlist explícita."
  exit 1
}
em_allowlist_csv "$SAAS1_WORKTREE_DB_NAME" "$SAAS1_DISPOSABLE_DB_ALLOWLIST" || {
  echo "A base da worktree não consta da allowlist explícita."
  exit 1
}
em_allowlist_csv "$SAAS1_DISPOSABLE_DB_HOST" "$SAAS1_DISPOSABLE_DB_HOST_ALLOWLIST" || {
  echo "O host não consta da allowlist explícita."
  exit 1
}
[[ "$SAAS1_DISPOSABLE_DB_NAME" =~ ^[A-Za-z0-9_]+$ && "$SAAS1_WORKTREE_DB_NAME" =~ ^[A-Za-z0-9_]+$ ]] || {
  echo "Os nomes das bases descartáveis contêm caracteres não permitidos."
  exit 1
}
[[ ! "${SAAS1_DISPOSABLE_DB_NAME,,}" =~ (prod|production|live) && ! "${SAAS1_WORKTREE_DB_NAME,,}" =~ (prod|production|live) ]] || {
  echo "Bases com nomes de produção não podem ser usadas neste script."
  exit 1
}

validar_base_descartavel() {
  local nome_esperado="$1"
  local configuracao
  configuracao="$(DB_DATABASE="$nome_esperado" php artisan tinker --execute='echo json_encode(["driver" => config("database.default"), "database" => DB::getDatabaseName(), "host" => config("database.connections.mysql.host"), "environment" => app()->environment()]);' 2>/dev/null | tail -1)" || {
    echo "Não foi possível identificar a ligação à base $nome_esperado."
    exit 1
  }

  SAAS1_EXPECTED_DB="$nome_esperado" SAAS1_EXPECTED_HOST="$SAAS1_DISPOSABLE_DB_HOST" SAAS1_CONFIG="$configuracao" php -r '
    $c = json_decode(getenv("SAAS1_CONFIG"), true);
    if (!is_array($c)
        || ($c["driver"] ?? null) !== "mysql"
        || ($c["database"] ?? null) !== getenv("SAAS1_EXPECTED_DB")
        || ($c["host"] ?? null) !== getenv("SAAS1_EXPECTED_HOST")
        || !in_array(strtolower((string) ($c["environment"] ?? "")), ["local", "testing"], true)) {
        fwrite(STDERR, "Ligação recusada: driver, base, host ou ambiente não corresponde à allowlist.\n");
        exit(1);
    }
  ' || exit 1

  echo "   Base validada: $nome_esperado @ $SAAS1_DISPOSABLE_DB_HOST"
}

validar_base_descartavel "$SAAS1_DISPOSABLE_DB_NAME"
validar_base_descartavel "$SAAS1_WORKTREE_DB_NAME"

consulta() {
  local base="${2:-$SAAS1_DISPOSABLE_DB_NAME}"
  DB_DATABASE="$base" php artisan tinker --execute="echo json_encode(DB::select(\"$1\"));" 2>/dev/null | tail -1
}

verificar_triggers_e_fks() {
  local base="${1:-$SAAS1_DISPOSABLE_DB_NAME}"
  local esperados=(adiantamento_abatimentos_sem_update adiantamento_abatimentos_sem_delete adiantamento_abatimentos_mesma_empresa \
    faturas_impedir_alteracao faturas_impedir_exclusao recibos_impedir_alteracao series_impedir_retrocesso)
  local triggers; triggers="$(consulta 'SHOW TRIGGERS' "$base")"
  for t in "${esperados[@]}"; do
    [[ "$triggers" == *"$t"* ]] || { echo "FALTA o trigger $t"; exit 1; }
  done
  local fks; fks="$(consulta "SELECT TABLE_NAME t, DELETE_RULE r FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'empresas' AND TABLE_NAME IN ('faturas','series','notas_credito_debito','recibos','agt_submissoes','adiantamento_abatimentos') AND DELETE_RULE <> 'RESTRICT'" "$base")"
  [ "$fks" = "[]" ] || { echo "FK da empresa ainda em CASCADE/SET NULL: $fks"; exit 1; }
  echo "   triggers e FKs OK"
}

echo "1/5 Instalação limpa"
DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate:fresh --force
verificar_triggers_e_fks

echo "2/5 Estado final sem migrations pendentes"
DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate:status | grep -q "Pending" && { echo "Há migrations pendentes."; exit 1; } || echo "   OK"

echo "3/5 Rollback das migrations novas e nova aplicação"
git fetch -q origin "${BASE_REF#origin/}" || true
NOVAS=$(git diff --name-only --diff-filter=A "$BASE_REF"...HEAD -- '*/database/migrations/*.php' | wc -l)
echo "   $NOVAS migrations novas face a $BASE_REF"
[ "$NOVAS" -gt 0 ] && DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate:rollback --step="$NOVAS" --force
DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate --force
verificar_triggers_e_fks

echo "4/5 Atualização a partir da $BASE_REF (schema da main -> schema da branch)"
TMP="$(mktemp -d)"; trap 'git worktree remove --force "$TMP" 2>/dev/null || true' EXIT
git worktree add -q --detach "$TMP" "$BASE_REF"
ln -s "$RAIZ/vendor" "$TMP/vendor"; cp "$RAIZ/.env" "$TMP/.env"
( cd "$TMP" && validar_base_descartavel "$SAAS1_WORKTREE_DB_NAME" && DB_DATABASE="$SAAS1_WORKTREE_DB_NAME" php artisan migrate:fresh --force )
DB_DATABASE="$SAAS1_WORKTREE_DB_NAME" php artisan migrate --force
verificar_triggers_e_fks "$SAAS1_WORKTREE_DB_NAME"

if [ -n "${DUMP_SQL:-}" ]; then
  echo "5/5 Atualização com dados reais de teste ($DUMP_SQL)"
  [[ -f "$DUMP_SQL" && -r "$DUMP_SQL" ]] || {
    echo "O dump SQL não existe ou não pode ser lido; nenhuma base foi alterada."
    exit 1
  }
  : "${SAAS1_MYSQL_USER:?Define o utilizador MySQL para importar o dump}"
  : "${SAAS1_MYSQL_PASSWORD:?Define a palavra-passe MySQL para importar o dump}"
  : "${SAAS1_MYSQL_PORT:?Define a porta MySQL para importar o dump}"
  DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan db:wipe --force
  mysql -h "$SAAS1_DISPOSABLE_DB_HOST" -P "$SAAS1_MYSQL_PORT" -u "$SAAS1_MYSQL_USER" -p"$SAAS1_MYSQL_PASSWORD" "$SAAS1_DISPOSABLE_DB_NAME" < "$DUMP_SQL"
  ANTES="$(consulta 'SELECT (SELECT COUNT(*) FROM faturas) f, (SELECT COUNT(*) FROM recibos) r, (SELECT COUNT(*) FROM fatura_linhas) l')"
  DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate --force
  DEPOIS="$(consulta 'SELECT (SELECT COUNT(*) FROM faturas) f, (SELECT COUNT(*) FROM recibos) r, (SELECT COUNT(*) FROM fatura_linhas) l')"
  [ "$ANTES" = "$DEPOIS" ] || { echo "Contagens mudaram: $ANTES -> $DEPOIS"; exit 1; }
  verificar_triggers_e_fks
  echo "   documentos antigos intactos: $DEPOIS"
else
  echo "5/5 Ignorado (define DUMP_SQL com um dump da main para testar com dados reais)"
fi

echo "Migrations verificadas."
\\t'* && "$lista" != *
  return 1
}

em_allowlist_csv "$SAAS1_DISPOSABLE_DB_NAME" "$SAAS1_DISPOSABLE_DB_ALLOWLIST" || {
  echo "A base principal não consta da allowlist explícita."
  exit 1
}
em_allowlist_csv "$SAAS1_WORKTREE_DB_NAME" "$SAAS1_DISPOSABLE_DB_ALLOWLIST" || {
  echo "A base da worktree não consta da allowlist explícita."
  exit 1
}
em_allowlist_csv "$SAAS1_DISPOSABLE_DB_HOST" "$SAAS1_DISPOSABLE_DB_HOST_ALLOWLIST" || {
  echo "O host não consta da allowlist explícita."
  exit 1
}
[[ "$SAAS1_DISPOSABLE_DB_NAME" =~ ^[A-Za-z0-9_]+$ && "$SAAS1_WORKTREE_DB_NAME" =~ ^[A-Za-z0-9_]+$ ]] || {
  echo "Os nomes das bases descartáveis contêm caracteres não permitidos."
  exit 1
}
[[ ! "${SAAS1_DISPOSABLE_DB_NAME,,}" =~ (prod|production|live) && ! "${SAAS1_WORKTREE_DB_NAME,,}" =~ (prod|production|live) ]] || {
  echo "Bases com nomes de produção não podem ser usadas neste script."
  exit 1
}

validar_base_descartavel() {
  local nome_esperado="$1"
  local configuracao
  configuracao="$(DB_DATABASE="$nome_esperado" php artisan tinker --execute='echo json_encode(["driver" => config("database.default"), "database" => DB::getDatabaseName(), "host" => config("database.connections.mysql.host"), "environment" => app()->environment()]);' 2>/dev/null | tail -1)" || {
    echo "Não foi possível identificar a ligação à base $nome_esperado."
    exit 1
  }

  SAAS1_EXPECTED_DB="$nome_esperado" SAAS1_EXPECTED_HOST="$SAAS1_DISPOSABLE_DB_HOST" SAAS1_CONFIG="$configuracao" php -r '
    $c = json_decode(getenv("SAAS1_CONFIG"), true);
    if (!is_array($c)
        || ($c["driver"] ?? null) !== "mysql"
        || ($c["database"] ?? null) !== getenv("SAAS1_EXPECTED_DB")
        || ($c["host"] ?? null) !== getenv("SAAS1_EXPECTED_HOST")
        || !in_array(strtolower((string) ($c["environment"] ?? "")), ["local", "testing"], true)) {
        fwrite(STDERR, "Ligação recusada: driver, base, host ou ambiente não corresponde à allowlist.\n");
        exit(1);
    }
  ' || exit 1

  echo "   Base validada: $nome_esperado @ $SAAS1_DISPOSABLE_DB_HOST"
}

validar_base_descartavel "$SAAS1_DISPOSABLE_DB_NAME"
validar_base_descartavel "$SAAS1_WORKTREE_DB_NAME"

consulta() {
  local base="${2:-$SAAS1_DISPOSABLE_DB_NAME}"
  DB_DATABASE="$base" php artisan tinker --execute="echo json_encode(DB::select(\"$1\"));" 2>/dev/null | tail -1
}

verificar_triggers_e_fks() {
  local base="${1:-$SAAS1_DISPOSABLE_DB_NAME}"
  local esperados=(adiantamento_abatimentos_sem_update adiantamento_abatimentos_sem_delete adiantamento_abatimentos_mesma_empresa \
    faturas_impedir_alteracao faturas_impedir_exclusao recibos_impedir_alteracao series_impedir_retrocesso)
  local triggers; triggers="$(consulta 'SHOW TRIGGERS' "$base")"
  for t in "${esperados[@]}"; do
    [[ "$triggers" == *"$t"* ]] || { echo "FALTA o trigger $t"; exit 1; }
  done
  local fks; fks="$(consulta "SELECT TABLE_NAME t, DELETE_RULE r FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'empresas' AND TABLE_NAME IN ('faturas','series','notas_credito_debito','recibos','agt_submissoes','adiantamento_abatimentos') AND DELETE_RULE <> 'RESTRICT'" "$base")"
  [ "$fks" = "[]" ] || { echo "FK da empresa ainda em CASCADE/SET NULL: $fks"; exit 1; }
  echo "   triggers e FKs OK"
}

echo "1/5 Instalação limpa"
DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate:fresh --force
verificar_triggers_e_fks

echo "2/5 Estado final sem migrations pendentes"
DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate:status | grep -q "Pending" && { echo "Há migrations pendentes."; exit 1; } || echo "   OK"

echo "3/5 Rollback das migrations novas e nova aplicação"
git fetch -q origin "${BASE_REF#origin/}" || true
NOVAS=$(git diff --name-only --diff-filter=A "$BASE_REF"...HEAD -- '*/database/migrations/*.php' | wc -l)
echo "   $NOVAS migrations novas face a $BASE_REF"
[ "$NOVAS" -gt 0 ] && DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate:rollback --step="$NOVAS" --force
DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate --force
verificar_triggers_e_fks

echo "4/5 Atualização a partir da $BASE_REF (schema da main -> schema da branch)"
TMP="$(mktemp -d)"; trap 'git worktree remove --force "$TMP" 2>/dev/null || true' EXIT
git worktree add -q --detach "$TMP" "$BASE_REF"
ln -s "$RAIZ/vendor" "$TMP/vendor"; cp "$RAIZ/.env" "$TMP/.env"
( cd "$TMP" && validar_base_descartavel "$SAAS1_WORKTREE_DB_NAME" && DB_DATABASE="$SAAS1_WORKTREE_DB_NAME" php artisan migrate:fresh --force )
DB_DATABASE="$SAAS1_WORKTREE_DB_NAME" php artisan migrate --force
verificar_triggers_e_fks "$SAAS1_WORKTREE_DB_NAME"

if [ -n "${DUMP_SQL:-}" ]; then
  echo "5/5 Atualização com dados reais de teste ($DUMP_SQL)"
  [[ -f "$DUMP_SQL" && -r "$DUMP_SQL" ]] || {
    echo "O dump SQL não existe ou não pode ser lido; nenhuma base foi alterada."
    exit 1
  }
  : "${SAAS1_MYSQL_USER:?Define o utilizador MySQL para importar o dump}"
  : "${SAAS1_MYSQL_PASSWORD:?Define a palavra-passe MySQL para importar o dump}"
  : "${SAAS1_MYSQL_PORT:?Define a porta MySQL para importar o dump}"
  DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan db:wipe --force
  mysql -h "$SAAS1_DISPOSABLE_DB_HOST" -P "$SAAS1_MYSQL_PORT" -u "$SAAS1_MYSQL_USER" -p"$SAAS1_MYSQL_PASSWORD" "$SAAS1_DISPOSABLE_DB_NAME" < "$DUMP_SQL"
  ANTES="$(consulta 'SELECT (SELECT COUNT(*) FROM faturas) f, (SELECT COUNT(*) FROM recibos) r, (SELECT COUNT(*) FROM fatura_linhas) l')"
  DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate --force
  DEPOIS="$(consulta 'SELECT (SELECT COUNT(*) FROM faturas) f, (SELECT COUNT(*) FROM recibos) r, (SELECT COUNT(*) FROM fatura_linhas) l')"
  [ "$ANTES" = "$DEPOIS" ] || { echo "Contagens mudaram: $ANTES -> $DEPOIS"; exit 1; }
  verificar_triggers_e_fks
  echo "   documentos antigos intactos: $DEPOIS"
else
  echo "5/5 Ignorado (define DUMP_SQL com um dump da main para testar com dados reais)"
fi

echo "Migrations verificadas."
\\n'* ]] || return 1
  IFS=',' read -r -a itens <<< "$lista"
  for item in "${itens[@]}"; do
    [ -n "$item" ] && [ "$item" = "$procurado" ] && return 0
  done
  return 1
}

em_allowlist_csv "$SAAS1_DISPOSABLE_DB_NAME" "$SAAS1_DISPOSABLE_DB_ALLOWLIST" || {
  echo "A base principal não consta da allowlist explícita."
  exit 1
}
em_allowlist_csv "$SAAS1_WORKTREE_DB_NAME" "$SAAS1_DISPOSABLE_DB_ALLOWLIST" || {
  echo "A base da worktree não consta da allowlist explícita."
  exit 1
}
em_allowlist_csv "$SAAS1_DISPOSABLE_DB_HOST" "$SAAS1_DISPOSABLE_DB_HOST_ALLOWLIST" || {
  echo "O host não consta da allowlist explícita."
  exit 1
}
[[ "$SAAS1_DISPOSABLE_DB_NAME" =~ ^[A-Za-z0-9_]+$ && "$SAAS1_WORKTREE_DB_NAME" =~ ^[A-Za-z0-9_]+$ ]] || {
  echo "Os nomes das bases descartáveis contêm caracteres não permitidos."
  exit 1
}
[[ ! "${SAAS1_DISPOSABLE_DB_NAME,,}" =~ (prod|production|live) && ! "${SAAS1_WORKTREE_DB_NAME,,}" =~ (prod|production|live) ]] || {
  echo "Bases com nomes de produção não podem ser usadas neste script."
  exit 1
}

validar_base_descartavel() {
  local nome_esperado="$1"
  local configuracao
  configuracao="$(DB_DATABASE="$nome_esperado" php artisan tinker --execute='echo json_encode(["driver" => config("database.default"), "database" => DB::getDatabaseName(), "host" => config("database.connections.mysql.host"), "environment" => app()->environment()]);' 2>/dev/null | tail -1)" || {
    echo "Não foi possível identificar a ligação à base $nome_esperado."
    exit 1
  }

  SAAS1_EXPECTED_DB="$nome_esperado" SAAS1_EXPECTED_HOST="$SAAS1_DISPOSABLE_DB_HOST" SAAS1_CONFIG="$configuracao" php -r '
    $c = json_decode(getenv("SAAS1_CONFIG"), true);
    if (!is_array($c)
        || ($c["driver"] ?? null) !== "mysql"
        || ($c["database"] ?? null) !== getenv("SAAS1_EXPECTED_DB")
        || ($c["host"] ?? null) !== getenv("SAAS1_EXPECTED_HOST")
        || !in_array(strtolower((string) ($c["environment"] ?? "")), ["local", "testing"], true)) {
        fwrite(STDERR, "Ligação recusada: driver, base, host ou ambiente não corresponde à allowlist.\n");
        exit(1);
    }
  ' || exit 1

  echo "   Base validada: $nome_esperado @ $SAAS1_DISPOSABLE_DB_HOST"
}

validar_base_descartavel "$SAAS1_DISPOSABLE_DB_NAME"
validar_base_descartavel "$SAAS1_WORKTREE_DB_NAME"

consulta() {
  local base="${2:-$SAAS1_DISPOSABLE_DB_NAME}"
  DB_DATABASE="$base" php artisan tinker --execute="echo json_encode(DB::select(\"$1\"));" 2>/dev/null | tail -1
}

verificar_triggers_e_fks() {
  local base="${1:-$SAAS1_DISPOSABLE_DB_NAME}"
  local esperados=(adiantamento_abatimentos_sem_update adiantamento_abatimentos_sem_delete adiantamento_abatimentos_mesma_empresa \
    faturas_impedir_alteracao faturas_impedir_exclusao recibos_impedir_alteracao series_impedir_retrocesso)
  local triggers; triggers="$(consulta 'SHOW TRIGGERS' "$base")"
  for t in "${esperados[@]}"; do
    [[ "$triggers" == *"$t"* ]] || { echo "FALTA o trigger $t"; exit 1; }
  done
  local fks; fks="$(consulta "SELECT TABLE_NAME t, DELETE_RULE r FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'empresas' AND TABLE_NAME IN ('faturas','series','notas_credito_debito','recibos','agt_submissoes','adiantamento_abatimentos') AND DELETE_RULE <> 'RESTRICT'" "$base")"
  [ "$fks" = "[]" ] || { echo "FK da empresa ainda em CASCADE/SET NULL: $fks"; exit 1; }
  echo "   triggers e FKs OK"
}

echo "1/5 Instalação limpa"
DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate:fresh --force
verificar_triggers_e_fks

echo "2/5 Estado final sem migrations pendentes"
DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate:status | grep -q "Pending" && { echo "Há migrations pendentes."; exit 1; } || echo "   OK"

echo "3/5 Rollback das migrations novas e nova aplicação"
git fetch -q origin "${BASE_REF#origin/}" || true
NOVAS=$(git diff --name-only --diff-filter=A "$BASE_REF"...HEAD -- '*/database/migrations/*.php' | wc -l)
echo "   $NOVAS migrations novas face a $BASE_REF"
[ "$NOVAS" -gt 0 ] && DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate:rollback --step="$NOVAS" --force
DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate --force
verificar_triggers_e_fks

echo "4/5 Atualização a partir da $BASE_REF (schema da main -> schema da branch)"
TMP="$(mktemp -d)"; trap 'git worktree remove --force "$TMP" 2>/dev/null || true' EXIT
git worktree add -q --detach "$TMP" "$BASE_REF"
ln -s "$RAIZ/vendor" "$TMP/vendor"; cp "$RAIZ/.env" "$TMP/.env"
( cd "$TMP" && validar_base_descartavel "$SAAS1_WORKTREE_DB_NAME" && DB_DATABASE="$SAAS1_WORKTREE_DB_NAME" php artisan migrate:fresh --force )
DB_DATABASE="$SAAS1_WORKTREE_DB_NAME" php artisan migrate --force
verificar_triggers_e_fks "$SAAS1_WORKTREE_DB_NAME"

if [ -n "${DUMP_SQL:-}" ]; then
  echo "5/5 Atualização com dados reais de teste ($DUMP_SQL)"
  [[ -f "$DUMP_SQL" && -r "$DUMP_SQL" ]] || {
    echo "O dump SQL não existe ou não pode ser lido; nenhuma base foi alterada."
    exit 1
  }
  : "${SAAS1_MYSQL_USER:?Define o utilizador MySQL para importar o dump}"
  : "${SAAS1_MYSQL_PASSWORD:?Define a palavra-passe MySQL para importar o dump}"
  : "${SAAS1_MYSQL_PORT:?Define a porta MySQL para importar o dump}"
  DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan db:wipe --force
  mysql -h "$SAAS1_DISPOSABLE_DB_HOST" -P "$SAAS1_MYSQL_PORT" -u "$SAAS1_MYSQL_USER" -p"$SAAS1_MYSQL_PASSWORD" "$SAAS1_DISPOSABLE_DB_NAME" < "$DUMP_SQL"
  ANTES="$(consulta 'SELECT (SELECT COUNT(*) FROM faturas) f, (SELECT COUNT(*) FROM recibos) r, (SELECT COUNT(*) FROM fatura_linhas) l')"
  DB_DATABASE="$SAAS1_DISPOSABLE_DB_NAME" php artisan migrate --force
  DEPOIS="$(consulta 'SELECT (SELECT COUNT(*) FROM faturas) f, (SELECT COUNT(*) FROM recibos) r, (SELECT COUNT(*) FROM fatura_linhas) l')"
  [ "$ANTES" = "$DEPOIS" ] || { echo "Contagens mudaram: $ANTES -> $DEPOIS"; exit 1; }
  verificar_triggers_e_fks
  echo "   documentos antigos intactos: $DEPOIS"
else
  echo "5/5 Ignorado (define DUMP_SQL com um dump da main para testar com dados reais)"
fi

echo "Migrations verificadas."
