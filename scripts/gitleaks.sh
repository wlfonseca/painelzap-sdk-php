#!/bin/sh
# Varredura de segredos local, antes do build e do push. Uso: scripts/gitleaks.sh [ref]
# Olha os commits feitos depois que o gitleaks entrou no projeto; sem [ref], também o que está alterado na pasta.
PATH="$PATH:/opt/homebrew/bin:/usr/local/bin"
cd "$(dirname "$0")/.." || exit 1
[ -e .git ] || exit 0 # build dentro do Docker: a varredura já rodou fora
if ! command -v gitleaks >/dev/null 2>&1; then
  echo "AVISO: gitleaks não instalado; seguindo sem varredura de segredos." >&2
  exit 0
fi
ref=$(git rev-parse --verify "${1:-HEAD}^{commit}") || exit 1
inicio=$(git log --diff-filter=A --format=%H "$ref" -- .githooks/pre-commit | tail -1)
if [ -n "$inicio" ]; then faixa="$inicio..$ref"; else faixa="$ref --not --remotes"; fi
gitleaks git --redact --no-banner --log-level warn -v --log-opts "$faixa" . &&
  { [ $# -gt 0 ] || gitleaks git --pre-commit --redact --no-banner --log-level warn -v .; } || {
  echo "ERRO: o gitleaks achou possível segredo (acima). Se for falso positivo, ajuste .gitleaks.toml." >&2
  exit 1
}
