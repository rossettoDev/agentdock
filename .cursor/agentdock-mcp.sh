#!/usr/bin/env bash
# Sobe o adaptador MCP do AgentDock no container, com a credencial deste clone.
# Nao imprime o conteudo de .cursor/agentdock.env.
set -euo pipefail

ENV_FILE="/home/rossetto/agentdock/.cursor/agentdock.env"
CONTAINER="agentdock_appserver_1"

if [[ ! -f "$ENV_FILE" ]]; then
  echo "Falta .cursor/agentdock.env." >&2
  exit 1
fi

eval "$(php -r '
$path = $argv[1];
$contents = file_get_contents($path);
if (!is_string($contents)) {
  fwrite(STDERR, "Nao foi possivel ler .cursor/agentdock.env.\n");
  exit(1);
}
$allowed = ["AGENT_BOARD_URL", "AGENT_BOARD_TOKEN", "AGENT_BOARD_WORKSPACE", "AGENT_BOARD_TIMEOUT"];
foreach (preg_split("/\r\n|\n|\r/", $contents) as $line) {
  $line = trim($line);
  if ($line === "" || str_starts_with($line, "#")) {
    continue;
  }
  $pair = explode("=", $line, 2);
  if (count($pair) !== 2 || !in_array($pair[0], $allowed, true)) {
    fwrite(STDERR, "Linha invalida em .cursor/agentdock.env.\n");
    exit(1);
  }
  $value = trim($pair[1]);
  if (
    (str_starts_with($value, "\"") && str_ends_with($value, "\""))
    || (str_starts_with($value, "'\''") && str_ends_with($value, "'\''"))
  ) {
    $value = substr($value, 1, -1);
  }
  echo "export " . $pair[0] . "=" . escapeshellarg($value) . "\n";
}
' "$ENV_FILE")"

exec docker exec -i \
  -e AGENT_BOARD_URL \
  -e AGENT_BOARD_TOKEN \
  -e AGENT_BOARD_WORKSPACE \
  -e AGENT_BOARD_TIMEOUT \
  "$CONTAINER" \
  php /app/tools/mcp-adapter/adapter.php
