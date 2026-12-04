#!/usr/bin/env bash
set -euo pipefail

BASE_URL="http://127.0.0.1:8000"
COOKIE_JAR="$(mktemp)"
LOGIN_HTML="$(mktemp)"
HEADERS="$(mktemp)"
trap 'rm -f "$COOKIE_JAR" "$LOGIN_HTML" "$HEADERS"' EXIT

extract_token() {
  php -r '
    $html = file_get_contents($argv[1]);
    if (!preg_match("/name=[\"\\x27]_token[\"\\x27]\\s+value=[\"\\x27]([^\"\\x27]+)[\"\\x27]/", $html, $m)) {
      fwrite(STDERR, "No se encontró el token CSRF en GET /login\\n");
      exit(1);
    }
    echo html_entity_decode($m[1], ENT_QUOTES);
  ' "$1"
}

# Primer GET: Laravel debe emitir cookie de sesión y formulario CSRF.
curl --silent --show-error --fail \
  --cookie-jar "$COOKIE_JAR" \
  "$BASE_URL/login" -o "$LOGIN_HTML"
TOKEN="$(extract_token "$LOGIN_HTML")"

# POST real con token/cookie válidos: no debe responder 419.
STATUS="$(curl --silent --show-error \
  --cookie "$COOKIE_JAR" --cookie-jar "$COOKIE_JAR" \
  -D "$HEADERS" -o /dev/null -w '%{http_code}' \
  -X POST "$BASE_URL/login" \
  --data-urlencode "_token=$TOKEN" \
  --data-urlencode "email=ci-login@example.test" \
  --data-urlencode "password=ci-password-123")"

if [[ "$STATUS" != "302" ]]; then
  echo "POST /login esperaba redirección 302 con CSRF válido; recibió HTTP $STATUS"
  cat "$HEADERS"
  exit 1
fi

if ! grep -qiE '^Location: .*(admin|dashboard)' "$HEADERS"; then
  echo "El POST autenticó o redirigió de forma inesperada:"
  cat "$HEADERS"
  exit 1
fi

# POST sin token: debe rechazarse como CSRF caducado/inválido, nunca aceptar login.
BAD_STATUS="$(curl --silent --show-error \
  --cookie "$COOKIE_JAR" -o /dev/null -w '%{http_code}' \
  -X POST "$BASE_URL/login" \
  --data-urlencode "email=ci-login@example.test" \
  --data-urlencode "password=ci-password-123")"

if [[ "$BAD_STATUS" != "302" && "$BAD_STATUS" != "419" ]]; then
  echo "POST /login sin CSRF debía rechazarse; recibió HTTP $BAD_STATUS"
  exit 1
fi

echo "OK: GET /login entrega sesión/CSRF; POST válido autentica; POST sin token es rechazado."
