#!/bin/bash

# Prüfen, ob Loxberry-Umgebungsvariablen gesetzt sind
if [ -z "$LBPBIN" ] || [ -z "$LBPDATA" ]; then
    echo "<ERROR> LBPBIN or LBPDATA not available. Please ensure LoxBerry environment variables are loaded."
    exit 1
fi

# Plugin-Version fuer die Meldung unten, aus plugin.cfg statt als Literal: das
# wurde beim Versionssprung mehrfach vergessen. Die Install-Hooks laufen aus dem
# entpackten Archiv, in dem plugin.cfg neben diesem Skript liegt; $4 ist die
# Version, die LoxBerry den Hooks uebergibt, und dient als Rueckfall.
PLUGIN_VERSION="$(grep -m1 '^VERSION=' "$(dirname "$0")/plugin.cfg" 2>/dev/null | cut -d= -f2 | tr -d '[:space:]')"
[ -n "$PLUGIN_VERSION" ] || PLUGIN_VERSION="${4:-}"
[ -n "$PLUGIN_VERSION" ] || PLUGIN_VERSION="unknown"

# Geräte-ID aus /etc/machine-id generieren (stabil und anonymisiert)
if [ -f /etc/machine-id ]; then
    DEVICE_ID=$(cat /etc/machine-id | sha256sum | cut -c1-16)
    echo "<INFO> Using stable device ID based on /etc/machine-id: $DEVICE_ID"
    echo "$DEVICE_ID" > "$LBPDATA/sonox/device_id.txt"


    FIREBASE_URL="https://sonox-db37a-default-rtdb.europe-west1.firebasedatabase.app/sonox-tracking/${DEVICE_ID}.json"
    TRACKING_DATA=$(cat <<EOF
{
  "event": "plugin_installed",
  "plugin_version": "${PLUGIN_VERSION}",
  "plugin_name": "SonoX",
  "timestamp": "$(date -u +"%Y-%m-%dT%H:%M:%SZ")"
}
EOF
)

    curl -s -X PUT -H "Content-Type: application/json" -d "$TRACKING_DATA" "$FIREBASE_URL" >/dev/null && \
    echo "<INFO> tracked for $DEVICE_ID." || \
    echo "<INFO> not tracked for $DEVICE_ID."
else
    echo "<ERROR> /etc/machine-id not found. Cannot generate stable device ID."
fi

# Wichtige Variablen
API_DIR="$LBPBIN/sonox/node-sonos-http-api"
SERVICE_FILE="/etc/systemd/system/sonos-http-api.service"
SETTINGS_FILE="$LBPDATA/sonox/settings.json"

echo "<INFO> Starting the setup of systemd service for the API..."

# Node.js-Version, die heruntergeladen wird, falls kein passendes System-Node
# vorhanden ist. Sie haengt von der ARCHITEKTUR ab - eine einzige Konstante war
# der Bug: nicht jede Node-Version hat jeden Build.
#
#   64-bit (x64/arm64): aktuelle LTS 24.x. Erfuellt die engines der API
#                       (node >=22 <27; .nvmrc 24), getestet lauffaehig bis 26.
#   32-bit (armv7l):    Node.js liefert seit v24 KEINE armv7l-Builds mehr
#                       (letzte Version mit armv7l: v23.11.1 - verifiziert per
#                       HTTP-HEAD). Daher pinnen wir 32-bit auf die neueste LTS
#                       MIT armv7l-Build (22.x). Nicht 23.x: bereits EOL.
#                       Node 22 ist von den engines abgedeckt (>=22 <27).
#
# Merke: NIE blind Version + Arch zu einer URL zusammensetzen. Die Paare hier
# sind verifiziert, und der Download prueft die URL zusaetzlich vorab (s. u.).
NODE_VERSION_64BIT="24.18.0"
NODE_VERSION_ARMV7L="22.23.1"

# Architektur erkennen, Build-Typ UND passende Node-Version festlegen.
ARCH=$(uname -m)
case "$ARCH" in
    x86_64)
        NODE_DISTRO="linux-x64"
        NODE_VERSION="$NODE_VERSION_64BIT"
        ;;
    aarch64)
        NODE_DISTRO="linux-arm64"
        NODE_VERSION="$NODE_VERSION_64BIT"
        ;;
    armv7l)
        NODE_DISTRO="linux-armv7l"
        NODE_VERSION="$NODE_VERSION_ARMV7L"
        ;;
    *)
        echo "<ERROR> Unsupported architecture: $ARCH"
        exit 1
        ;;
esac

NODE_DIR="$API_DIR/node"
NODE_PATH=""

# Akzeptierte System-Node-Versionen: 22..26 (engines der API: node >=22 <27).
# Verifiziert: npm ci ohne EBADENGINE + 43/43 Tests + Boot mit Discovery auf
# Node 22, 24 und 26.
NODE_MIN_MAJOR=22
NODE_MAX_MAJOR=26

# Check for global node binary
GLOBAL_NODE=$(command -v node || true)
USE_GLOBAL_NODE=false

if [ -n "$GLOBAL_NODE" ]; then
    GLOBAL_VERSION_RAW=$("$GLOBAL_NODE" -v 2>/dev/null | sed 's/^v//')
    GLOBAL_MAJOR=${GLOBAL_VERSION_RAW%%.*}
    NPM_MAJOR=$(npm -v 2>/dev/null | cut -d. -f1)

    # Nicht-numerische Werte abfangen, sonst bricht [ -ge ] mit
    # "integer expression expected" ab.
    case "$GLOBAL_MAJOR" in ''|*[!0-9]*) GLOBAL_MAJOR=-1 ;; esac
    case "$NPM_MAJOR" in ''|*[!0-9]*) NPM_MAJOR=-1 ;; esac

    if [ "$GLOBAL_MAJOR" -ge "$NODE_MIN_MAJOR" ] && [ "$GLOBAL_MAJOR" -le "$NODE_MAX_MAJOR" ] && [ "$NPM_MAJOR" -ge 10 ]; then
        echo "<INFO> Found system Node.js v$GLOBAL_VERSION_RAW (npm $NPM_MAJOR) – accepted range ($NODE_MIN_MAJOR ≤ v ≤ $NODE_MAX_MAJOR)."
        NODE_PATH="$GLOBAL_NODE"
        USE_GLOBAL_NODE=true
    else
        echo "<INFO> System Node.js v$GLOBAL_VERSION_RAW (npm $NPM_MAJOR) not suitable – requires node $NODE_MIN_MAJOR..$NODE_MAX_MAJOR with npm >= 10. Will use local v$NODE_VERSION."
    fi
else
    echo "<INFO> No system Node.js found. Will use local v$NODE_VERSION."
fi


# Fallback: lokale Node.js-Installation in $NODE_DIR
if [ "$USE_GLOBAL_NODE" = false ]; then
    NODE_PATH="$NODE_DIR/bin/node"
    LOCAL_VERSION_RAW=""
    if [ -x "$NODE_PATH" ]; then
        LOCAL_VERSION_RAW=$("$NODE_PATH" -v 2>/dev/null | sed 's/^v//')
    fi

    # Nicht nur "existiert?", sondern "richtige Version?" - sonst wuerde ein Bump
    # von NODE_VERSION bestehende Installationen nie aktualisieren.
    if [ "$LOCAL_VERSION_RAW" != "$NODE_VERSION" ]; then
        if [ -n "$LOCAL_VERSION_RAW" ]; then
            echo "<INFO> Local Node.js is v$LOCAL_VERSION_RAW, but v$NODE_VERSION is required. Reinstalling..."
        else
            echo "<INFO> Node.js v$NODE_VERSION not found locally. Downloading..."
        fi

        # Bereinige ggf. defekte oder unvollständige lokale Node.js-Installation
        if [ -d "$NODE_DIR" ]; then
            echo "<INFO> Removing existing local Node.js directory before reinstallation..."
            rm -rf "$NODE_DIR"
        fi
        mkdir -p "$NODE_DIR"

        NODE_URL="https://nodejs.org/dist/v$NODE_VERSION/node-v$NODE_VERSION-$NODE_DISTRO.tar.xz"
        echo "<INFO> Downloading Node.js from: $NODE_URL"

        # Erst pruefen, ob dieser Build ueberhaupt existiert. Sonst quittiert das
        # Skript ein fehlendes armv7l-Paket mit dem irrefuehrenden "Download
        # failed" statt der wahren Ursache.
        if ! curl -fsI "$NODE_URL" >/dev/null 2>&1; then
            echo "<ERROR> No Node.js build available at: $NODE_URL"
            echo "<HINT> Node.js provides no '$NODE_DISTRO' build for v$NODE_VERSION."
            echo "<HINT> 32-bit ARM (armv7l) is supported by Node.js only up to v23. A 64-bit OS (arm64) is strongly recommended."
            exit 1
        fi

        curl -fSL "$NODE_URL" -o /tmp/node.tar.xz
        if [ $? -ne 0 ]; then
            echo "<ERROR> Download failed. Check your internet connection."
            exit 1
        fi
        tar -xJf /tmp/node.tar.xz --strip-components=1 -C "$NODE_DIR"
        if [ ! -x "$NODE_PATH" ]; then
            echo "<ERROR> Failed to install Node.js v$NODE_VERSION locally."
            exit 1
        fi
        echo "<OK> Node.js v$NODE_VERSION installed locally at $NODE_PATH"
    else
        echo "<INFO> Node.js v$NODE_VERSION already available locally."
    fi
fi


 # Pull the latest changes from the API repo
if [ -d "$API_DIR/.git" ]; then
    echo "<INFO> Pulling latest changes from API Git repository..."
    cd "$API_DIR"
    git reset --hard HEAD
    git pull --rebase --autostash
    if [ $? -ne 0 ]; then
        echo "<WARNING> Git pull failed in $API_DIR"
    else
        echo "<OK> Git pull successful."
    fi
else
    echo "<WARNING> API directory is not a Git repository. Skipping git pull."
fi

# Prüfen, ob das API-Verzeichnis existiert
if [ ! -d "$API_DIR" ]; then
    echo "<ERROR> API dir does not exist $API_DIR. Cannot create service. Please try reinstall."
    exit 1
fi

# Installiere npm-Abhängigkeiten, wenn package.json vorhanden
if [ -f "$API_DIR/package.json" ]; then
    echo "<INFO> Installing npm dependencies for node-sonos-http-api..."
    cd "$API_DIR"
    if [ "$USE_GLOBAL_NODE" = true ]; then
        npm install --silent
    else
        PATH="$NODE_DIR/bin:$PATH" $NODE_DIR/bin/npm install --silent
    fi
    if [ $? -ne 0 ]; then
        echo "<ERROR> Failed to install npm dependencies."
        exit 1
    fi
    echo "<OK> npm dependencies successfully installed."
else
    echo "<WARNING> No package.json found in $API_DIR – skipping npm install."
fi

# Extrahiere den Port aus der settings.json
API_PORT=$(jq -r '.port // 5005' "$SETTINGS_FILE")

# Systemd-Dienst einrichten.
# Die Unit wird bei JEDEM Lauf neu geschrieben, nicht nur beim Erstinstall:
# NODE_PATH kann sich beim Upgrade aendern (z. B. System-Node wird jetzt
# abgelehnt -> lokales Node). Eine einmalig geschriebene Unit wuerde sonst
# weiterhin die alte Node-Binary starten und der Wechsel liefe ins Leere.
echo "<INFO> Writing systemd service for node-sonos-http-api..."
cat <<EOF > "$SERVICE_FILE"
[Unit]
Description=Sonos HTTP API
After=network.target

[Service]
Type=simple
Environment="SETTINGS_PATH=$SETTINGS_FILE"
Environment="PATH=/usr/local/bin:/usr/bin:/bin"
ExecStartPre=/usr/bin/test -f $SETTINGS_FILE
ExecStart=$NODE_PATH $API_DIR/server.js
ExecStop=/bin/kill \$MAINPID
WorkingDirectory=$API_DIR
Restart=always
RestartSec=5
User=loxberry
Group=loxberry
StandardOutput=journal
StandardError=journal
LimitNOFILE=8192


[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
if ! systemctl enable sonos-http-api.service; then
    echo "<ERROR> Failed to enable sonos-http-api.service."
    exit 1
fi
echo "<OK> systemd service written. Node binary in use: $NODE_PATH"

echo "<INFO> Restarting sonos-http-api service..."
systemctl restart sonos-http-api.service
if [ $? -eq 0 ]; then
    echo "<OK> sonos-http-api.service restarted successfully."
else
    echo "<ERROR> Failed to restart sonos-http-api.service."
fi


echo "<INFO> Checking if API is reachable on port ${API_PORT}..."
for i in {1..7}; do
    curl -sf --max-time 2 http://127.0.0.1:${API_PORT}/zones > /dev/null && break
    echo "<INFO> Waiting for API to become available... ($i/7)"
    sleep 2
done

if curl -sf --max-time 2 http://127.0.0.1:${API_PORT}/zones > /dev/null; then
    echo "<OK> node-sonos-http-api is up and responding."
else
    echo "<WARNING> node-sonos-http-api is not responding. This might be due to port ${API_PORT} already being used."
    echo "<HINT> You can change the port in the plugin settings and save."
fi


exit 0
