#!/bin/sh
# Segurança local, antes do build. O gitleaks barra; OSV-Scanner, Trivy e Semgrep só avisam.
#   scripts/seguranca.sh [ref]          sem ref: o que está na pasta, inclusive mudança sem commit
#   scripts/seguranca.sh --tudo         Semgrep no projeto inteiro (o padrão é só o que mudou desde a entrada do gitleaks)
#   scripts/seguranca.sh --imagem NOME  imagem já construída neste computador
# Relatórios completos em .git/seguranca/. Precisa de Docker e jq; sem eles, avisa e segue.
OSV=ghcr.io/google/osv-scanner:v2.7.1@sha256:a70ffffc2bfd33482953e5d6b64c6fcdb30239717a07b0f0d3ab2859ce3e4cde
TRIVY=ghcr.io/aquasecurity/trivy:0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36
SEMGREP=semgrep/semgrep:1.189.0@sha256:2408c330d17e5454690bb878ecbe48161ca20dca131c763128f0dc4b01e27d40

cd "$(dirname "$0")/.." || exit 1
[ -e .git ] || exit 0 # build dentro do Docker: a varredura já rodou fora
tudo="" imagem=""
case "${1:-}" in
  --tudo) tudo=1; shift ;;
  --imagem) imagem="${2:?informe a imagem}" ;;
esac
if [ -z "$imagem" ] && [ -f scripts/gitleaks.sh ]; then sh scripts/gitleaks.sh "$@" || exit 1; fi
if ! command -v jq >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
  echo "AVISO: Docker parado ou jq ausente; seguindo sem OSV-Scanner, Trivy e Semgrep." >&2
  exit 0
fi

rel="$(cd "$(git rev-parse --git-common-dir)" && pwd)/seguranca"
mkdir -p "$rel"
tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT
trivy() { docker run --rm -i --memory 1g -v seguranca-cache:/root/.cache -v "$tmp:/w:ro" "$TRIVY" "$@"; }
resumo_trivy='. as $r|[.Results[]?.Vulnerabilities[]?]|unique_by(.VulnerabilityID+.PkgName)|map(select(.FixedVersion)) as $c|"com correção: \($c|map(select(.Severity=="CRITICAL"))|length) críticas e \($c|map(select(.Severity=="HIGH"))|length) altas; sem correção: \(length-($c|length))"+(if $r.Metadata.OS.EOSL then "; SISTEMA SEM SUPORTE (\($r.Metadata.OS.Family) \($r.Metadata.OS.Name))" else "" end)'

if [ -n "$imagem" ]; then
  docker save "$imagem" -o "$tmp/i.tar" && chmod 644 "$tmp/i.tar" &&
    trivy image -q --cache-backend memory --scanners vuln --severity HIGH,CRITICAL --format json --input /w/i.tar >"$rel/imagem.json" 2>"$rel/imagem.log" &&
    echo "Trivy, imagem $imagem: $(jq -r "$resumo_trivy" "$rel/imagem.json")" >&2 ||
    echo "AVISO: o Trivy não conseguiu olhar $imagem (ver $rel/imagem.log)." >&2
  exit 0
fi

ref="${1:-$(git stash create 2>/dev/null)}"
ref=$(git rev-parse --verify "${ref:-HEAD}^{commit}") || exit 1
arvore=$(git rev-parse "$ref^{tree}")
if [ -z "$tudo" ] && [ -n "$(find "$rel/$arvore" -mtime -1 2>/dev/null)" ]; then cat "$rel/$arvore" >&2; exit 0; fi
mkdir "$tmp/src" "$tmp/sg"
git archive "$ref" | tar -x -C "$tmp/src" || exit 1
echo "Segurança: OSV-Scanner, Trivy e Semgrep (só avisam)..." >&2

(
  docker run --rm --memory 1g -v "$tmp/src:/src:ro" "$OSV" scan source -r --format json /src >"$rel/osv.json" 2>"$rel/osv.log"
  case $? in
    0|1) jq -r '[.results[]?.packages[]?|.package as $p|.groups[]?|{p:"\($p.name)@\($p.version)",s:((.max_severity|tonumber?)//0)}]|unique
      |"OSV-Scanner, dependências: \(map(select(.s>=9))|length) críticas, \(map(select(.s>=7 and .s<9))|length) altas"
      +(map(select(.s>=9).p)|unique|if length>0 then "\n  críticas em: "+(.[:8]|join(", "))+(if length>8 then " e mais \(length-8)" else "" end) else "" end)' "$rel/osv.json" ;;
    128) echo "OSV-Scanner: projeto sem lista de dependências." ;;
    *) echo "AVISO: o OSV-Scanner falhou (ver $rel/osv.log)." && : >"$tmp/falhou" ;;
  esac
) >"$tmp/1" 2>&1 &
(
  if trivy config -q --cache-backend memory --severity HIGH,CRITICAL --skip-dirs '**/vendor' --skip-dirs '**/node_modules' --format json /w/src >"$rel/config.json" 2>"$rel/config.log"; then
    jq -r '[.Results[]?|.Target as $t|.Misconfigurations[]?|{t:$t,m:.Title}]|unique|"Trivy, Dockerfile e infra: \(length) problemas altos ou críticos"+(.[:5]|map("\n  \(.t): \(.m)")|join(""))' "$rel/config.json"
  else echo "AVISO: o Trivy falhou (ver $rel/config.log)."; : >"$tmp/falhou"; fi
  # Imagem base do estágio final de cada Dockerfile, lida direto do registry.
  git ls-tree -r --name-only "$ref" | grep -E '(^|/)Dockerfile[^/]*$' | grep -vE '(^|/)(vendor|node_modules)/|dockerignore$' | while read -r d; do
    awk 'toupper($1)=="FROM"{i=2; while($i ~ /^--/)i++; b=$i; if(b in a)b=a[b]; if(toupper($(i+1))=="AS")a[$(i+2)]=b} END{if(b!="" && b!="scratch" && b !~ /\$/)print b}' "$tmp/src/$d"
  done | sort -u >"$tmp/bases"
  while read -r b; do
    if trivy image -q --cache-backend memory --image-src remote --platform linux/amd64 --scanners vuln --severity HIGH,CRITICAL --format json "$b" >"$tmp/b.json" 2>>"$rel/config.log" </dev/null; then
      echo "Trivy, imagem base $b: $(jq -r "$resumo_trivy" "$tmp/b.json")"
    else echo "AVISO: o Trivy não conseguiu ler a imagem base $b."; fi
  done <"$tmp/bases"
) >"$tmp/2" 2>&1 &
(
  inicio=$(git log --diff-filter=A --format=%H "$ref" -- .githooks/pre-commit | tail -1)
  alvo="arquivos mudados" pasta="$tmp/sg"
  if [ -n "$tudo" ]; then pasta="$tmp/src" alvo="projeto inteiro"
  elif [ -n "$inicio" ]; then git diff --name-only --diff-filter=d -z "$inicio" "$ref" | (cd "$tmp/src" && xargs -0 sh -c '[ $# -eq 0 ] || tar -cf - -- "$@"' _) | tar -x -C "$tmp/sg" 2>/dev/null; fi
  if docker run --rm --memory 3g -v "$pasta:/src:ro" "$SEMGREP" semgrep scan --metrics=off --disable-version-check -q -j 2 --timeout 10 --config p/default --severity ERROR --exclude vendor --exclude node_modules --exclude '*.min.js' --json /src >"$rel/semgrep.json" 2>"$rel/semgrep.log"; then
    jq -r --arg a "$alvo" '.results|"Semgrep, \($a): \(length) alertas graves"+(.[:8]|map("\n  \(.path|sub("^/src/";"")):\(.start.line) \(.check_id|split(".")|last)")|join(""))' "$rel/semgrep.json"
  else echo "AVISO: o Semgrep falhou (ver $rel/semgrep.log)."; : >"$tmp/falhou"; fi
) >"$tmp/3" 2>&1 &
wait
cat "$tmp/1" "$tmp/2" "$tmp/3" >"$tmp/r"
echo "Relatórios: $rel" >>"$tmp/r"
cat "$tmp/r" >&2
find "$rel" -type f -name '????????????????????????????????????????' -mtime +7 -delete
[ -n "$tudo" ] || [ -e "$tmp/falhou" ] || cp "$tmp/r" "$rel/$arvore"
exit 0
