#!/usr/bin/env bash
# Instala MariamIA (asistente de pedidos de farmasysdoc) en el n8n y el Evolution de PRODUCCIÓN
# (chicago-web01, proyecto /opt/whatsapp-sales-agent/deploy), al lado del bot Sol, sin tocar sus flujos
# ni sus líneas.
#
# Uso, en chicago-web01, dentro de /opt/whatsapp-sales-agent/deploy:
#   ./import-mariamia-prod.sh ./isabella-workflow.json
#
# Pide el «Token para n8n» del panel Asistente WhatsApp de farmasysdoc (no se muestra al escribirlo).
# Qué hace:
#   1. Crea la instancia «farmadoc» en Evolution si no existe. No toca sol ni sol2.
#   2. Importa el flujo MariamIA (ID fijo, webhook /webhook/mariamia) y sus credenciales:
#        · «Farmasysdoc · MariamIA» = Bearer + token del asistente
#        · «Gemini API (x-goog-api-key)» = la clave de Gemini que ya usa Sol (../n8n/credentials.gemini.json)
#        · «Google Gemini» = la credencial de Sol (WASalesGeminiCred1)
#   3. Lo publica y reinicia n8n (Sol se pausa unos 15 s).
# Se puede repetir: reemplaza el flujo y las credenciales de MariamIA. DRY_RUN=1 solo arma los archivos.
set -euo pipefail
cd "$(dirname "$0")"

WORKFLOW="${1:-./isabella-workflow.json}"
INSTANCE="farmadoc"
WF_ID="MariamiaFarmadoc1"
API_CRED="MariamiaApiCred01"
GEM_CRED="MariamiaGemHdr001"
SOL_GEMINI="WASalesGeminiCred1"
OUT="../n8n/mariamia"

[ -f "$WORKFLOW" ] || { echo "❌ No encuentro el flujo: $WORKFLOW (cópialo desde farmasysdoc: deploy/n8n/isabella-workflow.json)"; exit 1; }
[ -f ../n8n/credentials.gemini.json ] || { echo "❌ Falta ../n8n/credentials.gemini.json (la clave de Gemini de Sol)"; exit 1; }
[ -f .env ] || { echo "❌ Corre el script dentro de /opt/whatsapp-sales-agent/deploy"; exit 1; }

TOKEN="${MARIAMIA_TOKEN:-}"
if [ -z "$TOKEN" ]; then
  read -rsp "Token para n8n (panel Asistente WhatsApp de farmasysdoc): " TOKEN; echo
fi
[ "${#TOKEN}" -ge 20 ] || { echo "❌ El token es muy corto: cópialo completo del panel."; exit 1; }

echo "▶ 1/5 Instancia «$INSTANCE» en Evolution…"
EVO_KEY="$(grep -E '^EVOLUTION_API_KEY=' .env | cut -d= -f2- | tr -d '\r')"
EVO_PORT="$(grep -E '^EVOLUTION_PORT=' .env | cut -d= -f2- | tr -d '\r')"; EVO_PORT="${EVO_PORT:-8081}"
EVO="http://127.0.0.1:${EVO_PORT}"
state="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 -H "apikey: $EVO_KEY" "$EVO/instance/connectionState/$INSTANCE" || true)"
if [ "$state" = "404" ]; then
  if [ "${DRY_RUN:-0}" = "1" ]; then
    echo "   DRY_RUN: la instancia no existe; se crearía."
  else
    created="$(curl -s -o /dev/null -w '%{http_code}' --max-time 30 -X POST "$EVO/instance/create" \
      -H "apikey: $EVO_KEY" -H 'Content-Type: application/json' \
      -d "{\"instanceName\":\"$INSTANCE\",\"integration\":\"WHATSAPP-BAILEYS\",\"qrcode\":false,\"groupsIgnore\":true,\"readMessages\":false,\"alwaysOnline\":false,\"syncFullHistory\":false}" || true)"
    case "$created" in 200|201) echo "   ✅ instancia creada (el número se vincula después desde farmasysdoc)";; *) echo "❌ Evolution no creó la instancia (HTTP $created)"; exit 1;; esac
  fi
elif [ "$state" = "200" ]; then
  echo "   ✅ ya existe"
else
  echo "❌ Evolution respondió HTTP $state (¿está arriba? ¿clave correcta?)"; exit 1
fi
unset EVO_KEY

echo "▶ 2/5 Revisando la credencial de Gemini de Sol…"
if ! docker compose exec -T n8n n8n export:credentials --id="$SOL_GEMINI" --output=/tmp/mariamia-check.json >/dev/null 2>&1; then
  echo "❌ No existe la credencial $SOL_GEMINI en este n8n. Sin ella MariamIA no puede pensar."; exit 1
fi
docker compose exec -T n8n rm -f /tmp/mariamia-check.json >/dev/null 2>&1 || true
echo "   ✅ existe"

echo "▶ 3/5 Armando flujo y credenciales…"
mkdir -p "$OUT"
umask 077
TOKEN="$TOKEN" python3 - "$WORKFLOW" "$OUT" "$WF_ID" "$API_CRED" "$GEM_CRED" "$SOL_GEMINI" <<'PY'
import json, os, sys
src, out, wf_id, api_cred, gem_cred, sol_gemini = sys.argv[1:7]
gem_key = json.load(open('../n8n/credentials.gemini.json'))[0]['data']['apiKey']
creds = [
    {"id": api_cred, "name": "Farmasysdoc · MariamIA", "type": "httpHeaderAuth",
     "data": {"name": "Authorization", "value": "Bearer " + os.environ["TOKEN"]}},
    {"id": gem_cred, "name": "Gemini API (x-goog-api-key)", "type": "httpHeaderAuth",
     "data": {"name": "x-goog-api-key", "value": gem_key}},
]
json.dump(creds, open(os.path.join(out, "credentials.json"), "w"), ensure_ascii=False)

wf = json.load(open(src))
wf["id"] = wf_id
wf["name"] = "MariamIA · Pedidos por WhatsApp (Farmadoc)"
wf["active"] = False
by_name = {
    "Farmasysdoc · Isabella": (api_cred, "Farmasysdoc · MariamIA"),
    "Gemini API (x-goog-api-key)": (gem_cred, "Gemini API (x-goog-api-key)"),
    "Google Gemini": (sol_gemini, "Google Gemini · sales-bot"),
}
missing = set()
for node in wf["nodes"]:
    if node["type"].endswith(".webhook"):
        node["parameters"]["path"] = "mariamia"
        node["webhookId"] = "mariamia-farmadoc-turno"
    for kind, ref in (node.get("credentials") or {}).items():
        target = by_name.get(ref.get("name"))
        if target is None:
            missing.add(ref.get("name"))
            continue
        node["credentials"][kind] = {"id": target[0], "name": target[1]}
if missing:
    sys.exit("credenciales sin mapear: " + ", ".join(sorted(missing)))
json.dump(wf, open(os.path.join(out, "workflow.json"), "w"), ensure_ascii=False, indent=1)
print("   ✅ flujo con %d nodos, webhook /webhook/mariamia" % len(wf["nodes"]))
PY
unset TOKEN
chmod a+r "$OUT/workflow.json" "$OUT/credentials.json"

if [ "${DRY_RUN:-0}" = "1" ]; then
  rm -f "$OUT/credentials.json"
  echo "DRY_RUN: archivos armados en $OUT (credenciales borradas). No se importó nada."
  exit 0
fi

echo "▶ 4/5 Importando en n8n (Sol se pausa unos segundos al reiniciar)…"
trap 'rm -f "$OUT/credentials.json"' EXIT
docker compose exec -T n8n n8n import:credentials --input=/data/workflows/mariamia/credentials.json 2>&1 | grep -iE "import|error" || true
rm -f "$OUT/credentials.json"
docker compose exec -T n8n n8n import:workflow --input=/data/workflows/mariamia/workflow.json 2>&1 | grep -iE "import|error" || true
docker compose exec -T n8n n8n publish:workflow --id="$WF_ID" 2>/dev/null \
  || docker compose exec -T n8n n8n update:workflow --id="$WF_ID" --active=true
docker compose restart n8n >/dev/null
echo "   ✅ importado y publicado"

echo "▶ 5/5 Comprobando…"
for i in $(seq 1 30); do
  code="$(curl -s -o /dev/null -w '%{http_code}' -X POST http://127.0.0.1:5678/webhook/mariamia -H 'Content-Type: application/json' -d '{}' || true)"
  [ "$code" != "000" ] && [ "$code" != "404" ] && break
  sleep 2
done
case "$code" in
  401|403) echo "   ✅ /webhook/mariamia responde y exige el token (HTTP $code)";;
  *) echo "   ⚠️  /webhook/mariamia respondió HTTP $code: revisa el flujo en n8n";;
esac
curl -s --max-time 5 http://127.0.0.1:5678/healthz | grep -q ok && echo "   ✅ n8n arriba (Sol sigue funcionando)" || echo "   ⚠️  n8n no responde a /healthz"
echo
echo "Listo. En farmasysdoc → Asistente WhatsApp:"
echo "  · URL del webhook de n8n:  https://ia.tudrgroup.com/webhook/mariamia"
echo "  · Evolution URL:           https://ia.tudrgroup.com/evolution-farmadoc   ·   Instancia: $INSTANCE"
