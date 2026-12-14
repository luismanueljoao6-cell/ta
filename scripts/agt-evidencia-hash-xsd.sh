#!/usr/bin/env bash
# Evidência reproduzível: comprimentos de assinatura/JWS face ao limite Hash do XSD SAF-T AO.
# Usa chaves descartáveis num directório temporário; nunca lê chaves do projecto.
set -euo pipefail

raiz="$(git rev-parse --show-toplevel 2>/dev/null || pwd)"
xsd="${FATURACAO_SAFT_XSD_PATH:-$raiz/Modules/Faturacao/resources/xsd/SAFTAO1.01_01.xsd}"
sha_adoptado="c0d3410861cf2256a4088f05f92ba75dc616019af0ed69825c164bc15c7bb952"

command -v openssl >/dev/null 2>&1 || { echo "ERRO: openssl não encontrado." >&2; exit 1; }
command -v php >/dev/null 2>&1 || { echo "ERRO: PHP não encontrado." >&2; exit 1; }
[ -f "$xsd" ] || { echo "ERRO: XSD não encontrado: $xsd" >&2; exit 1; }

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
export XSD_EVIDENCIA="$xsd"

# Lê os tipos directamente do XSD, sem assumir que a definição ocupa uma linha.
# As expressões XPath usam aspas duplas para não terminar a string PHP delimitada
# por aspas simples no argumento de php -r.
limites="$(php -r '
$doc = new DOMDocument();
if (!$doc->load(getenv("XSD_EVIDENCIA"))) { fwrite(STDERR, "XSD XML inválido.\\n"); exit(2); }
$xp = new DOMXPath($doc);
$xp->registerNamespace("xs", "http://www.w3.org/2001/XMLSchema");
foreach (["Hash" => "SAFAOtextTypeMandatoryMax172Car", "HashControl" => "SAFAOtextTypeMandatoryMax70Car"] as $campo => $tipo) {
    $n = $xp->query(sprintf("//xs:element[@name=\\"%s\\"]", $campo))->item(0);
    if (!$n || $n->getAttribute("type") !== $tipo) { fwrite(STDERR, "Tipo inesperado para $campo.\\n"); exit(3); }
    $t = $xp->query(sprintf("//xs:simpleType[@name=\\"%s\\"]//xs:maxLength", $tipo))->item(0);
    if (!$t) { fwrite(STDERR, "maxLength ausente para $tipo.\\n"); exit(4); }
    echo $campo, "=", $t->getAttribute("value"), PHP_EOL;
}
')"
lim_hash="$(printf '%s\\n' "$limites" | sed -n 's/^Hash=//p')"
lim_controle="$(printf '%s\\n' "$limites" | sed -n 's/^HashControl=//p')"
[ -n "$lim_hash" ] && [ -n "$lim_controle" ] || { echo "ERRO: não foi possível obter os limites do XSD." >&2; exit 1; }

if command -v sha256sum >/dev/null 2>&1; then
  sha_xsd="$(sha256sum "$xsd" | awk '{print $1}')"
else
  sha_xsd="$(shasum -a 256 "$xsd" | awk '{print $1}')"
fi

b64url() { openssl base64 -A | tr '+/' '-_' | tr -d '='; }
payload='{"documentNo":"FT FT2026/1","taxRegistrationNumber":"5000000000","documentType":"FT","documentDate":"2026-12-14","customerTaxID":"999999999","customerCountry":"AO","companyName":"Empresa Exemplo, Lda","documentTotals":{"taxPayable":14,"netTotal":100,"grossTotal":114}}'
cabecalho='{"alg":"RS256","typ":"JWT"}'
entrada="$(printf '%s' "$cabecalho" | b64url).$(printf '%s' "$payload" | b64url)"

printf '%s\\n' "== Comprimento Hash SAF-T AO vs assinatura da API AGT =="
printf 'XSD: %s\\nSHA-256: %s\\n' "$xsd" "$sha_xsd"
if [ "$sha_xsd" = "$sha_adotado" ]; then
  echo "Identidade: XSD adoptado pelo projecto"
else
  echo "ATENÇÃO: SHA diferente do XSD adoptado; não concluir sem rever a referência."
fi
printf 'Hash maxLength: %s | HashControl maxLength: %s\\n' "$lim_hash" "$lim_controle"
echo "Payload sintético: não contém dados de cliente real."
echo "RSA / RS256 — assinatura Base64URL e JWS compacto:"
for bits in 2048 3072 4096; do
  openssl genrsa -out "$tmp/key.pem" "$bits" >/dev/null 2>&1
  printf '%s' "$entrada" | openssl dgst -sha256 -sign "$tmp/key.pem" -out "$tmp/signature.bin"
  assinatura="$(b64url < "$tmp/signature.bin")"
  jws="$entrada.$assinatura"
  estado_assinatura="cabe"
  estado_jws="cabe"
  [ "${#assinatura}" -le "$lim_hash" ] || estado_assinatura="EXCEDE"
  [ "${#jws}" -le "$lim_hash" ] || estado_jws="EXCEDE"
  printf 'RSA-%s: assinatura=%s (%s); JWS compacto=%s (%s); limite Hash=%s\\n' \\
    "$bits" "${#assinatura}" "$estado_assinatura" "${#jws}" "$estado_jws" "$lim_hash"
done

echo
echo "NOTA: a documentação AGT consultada contém descrições não coincidentes sobre"
echo "jwsDocumentSignature (JWS compacto vs assinatura Base64URL e comprimento fixo 256)."
echo "Este ensaio mede ambas as representações; não decide qual a AGT exige no campo Hash."
echo "Não altera nem recomenda alterar Hash, HashControl, chaves ou bloqueios fiscais."
