# Shared helpers for the bin/ scripts. Source, don't execute.
#
# Every PHP tool runs inside the Docker stack defined in docker/, so the host
# needs only Docker. Each checkout (e.g. each git worktree) gets its own
# Compose project, derived from its path, so several can run at once.
set -euo pipefail

TEAMS_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
if [[ -z "${COMPOSE_PROJECT_NAME:-}" ]]; then
    slug="$(basename "$TEAMS_ROOT" | tr '[:upper:]' '[:lower:]' | tr -c 'a-z0-9\n' '-' | cut -c1-20)"
    hash="$(printf '%s' "$TEAMS_ROOT" | cksum | cut -d' ' -f1)"
    export COMPOSE_PROJECT_NAME="teams-${slug}-${hash}"
fi

MODULE_DIR="modules/Teams"

dc() {
    docker compose -f "$TEAMS_ROOT/docker/docker-compose.yml" "$@"
}

# Run a command in the Omeka container, from the Omeka root.
in_omeka() {
    dc exec -T omeka "$@"
}

ensure_up() {
    if [[ -z "$(dc ps --status running --quiet omeka 2>/dev/null)" ]]; then
        echo "Starting stack ${COMPOSE_PROJECT_NAME}..." >&2
        dc up -d --wait >&2
        in_omeka bash "$MODULE_DIR/docker/install.sh" >&2
    fi
}
