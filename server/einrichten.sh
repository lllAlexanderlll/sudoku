#!/bin/sh
# Einmalige Einrichtung auf dem Server (Apache mit PHP): Passwortschutz, Historien-Skript und die Seite.
# Braucht nur SFTP, keinen Shell-Zugang.
#
#   server/einrichten.sh ziel adresse benutzername [ordner]
#
#   ziel          SFTP-Zugang wie bei scp: ein Host aus ~/.ssh/config oder anmeldung@server
#   adresse       Adresse, unter der der Ordner im Web erreichbar ist, z. B. https://sudoku.example.de
#   benutzername  Name für die Anmeldung an der Seite; das Passwort wird abgefragt
#   ordner        Ordner auf dem Server, falls der SFTP-Zugang nicht direkt darin landet (Vorgabe: .)
#
# Für einen weiteren Benutzer oder ein neues Passwort einfach noch einmal aufrufen.
# Danach genügt für eine neue Fassung der Seite:  scp index.html ziel:
set -eu

if [ $# -lt 3 ] || [ $# -gt 4 ]; then
  echo "Aufruf: $0 ziel adresse benutzername [ordner]" >&2
  exit 1
fi
ZIEL=$1
URL=${2%/}
NUTZER=$3
ORDNER=${4:-.}
HIER=$(cd "$(dirname "$0")" && pwd)
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

# Ist für das Ziel in ~/.ssh/config eine gemeinsame Verbindung eingerichtet (ControlMaster, ControlPath),
# wird sie hier einmal geöffnet, wie mit „ssh -fN ziel“ von Hand. Das Passwort des Zugangs wird dann nur
# an dieser Stelle abgefragt, alle Übertragungen laufen ohne weitere Abfrage darüber.
if ssh -G "$ZIEL" 2>/dev/null | grep -Eq '^controlmaster (auto|true|yes)$' && ! ssh -O check "$ZIEL" 2>/dev/null; then
  echo "Öffne die Verbindung zu $ZIEL ..."
  ssh -fN "$ZIEL"
fi

# SFTP-Befehle aus einer Datei ausführen. Bricht beim ersten Fehler ab; Zeilen mit „-“ davor dürfen scheitern.
# BatchMode=no: das Passwort des Zugangs darf trotzdem abgefragt werden.
sftp_run() {
  if ! sftp -q -o BatchMode=no -b "$1" "$ZIEL" >/dev/null 2>"$TMP/sftp.log"; then
    cat "$TMP/sftp.log" >&2
    echo "Die Übertragung per SFTP ist gescheitert." >&2
    exit 1
  fi
}

# 1. Was liegt schon auf dem Server?
cat > "$TMP/holen" <<EOF
-get "$ORDNER/.htaccess" "$TMP/alt.htaccess"
-get "$ORDNER/.htpasswd" "$TMP/.htpasswd"
EOF
sftp_run "$TMP/holen"

# 2. Absoluter Pfad des Ordners auf dem Server, für die Passwortdatei
if [ -f "$TMP/alt.htaccess" ]; then
  if ! grep -q 'AuthName "Sudoku"' "$TMP/alt.htaccess"; then
    echo "Auf dem Server liegt schon eine andere .htaccess. Bitte die Zeilen aus server/htaccess von Hand dort einfügen." >&2
    exit 1
  fi
  ABS=$(sed -n 's|^AuthUserFile "\(.*\)/\.htpasswd"$|\1|p' "$TMP/alt.htaccess")
else
  # Ohne Shell verrät nur PHP den Pfad: eine Datei mit zufälligem Namen hochladen, abrufen, wieder löschen
  PROBE="pfad-$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n').php"
  printf '%s\n' "<?php header('Content-Type: text/plain'); echo __DIR__;" > "$TMP/$PROBE"
  echo "put \"$TMP/$PROBE\" \"$ORDNER/$PROBE\"" > "$TMP/probe-hin"
  echo "rm \"$ORDNER/$PROBE\"" > "$TMP/probe-weg"
  sftp_run "$TMP/probe-hin"
  ABS=$(curl -fsS --max-time 20 "$URL/$PROBE" || true)
  sftp_run "$TMP/probe-weg"
fi
case "$ABS" in
  /*) ;;
  *) ABS= ;;
esac
if [ -z "$ABS" ] || [ "$(printf '%s' "$ABS" | wc -l)" -ne 0 ] || printf '%s' "$ABS" | grep -q '[<>"|]'; then
  echo "Der Pfad des Ordners ließ sich nicht ermitteln. Zeigt $URL auf diesen Ordner, und läuft dort PHP?" >&2
  exit 1
fi
echo "Ordner auf dem Server: $ABS"

# 3. Benutzer anlegen oder Passwort ändern; andere Benutzer bleiben erhalten
if [ -f "$TMP/.htpasswd" ]; then
  htpasswd -B "$TMP/.htpasswd" "$NUTZER"
else
  htpasswd -B -c "$TMP/.htpasswd" "$NUTZER"
fi

# 4. Hochladen
sed "s|@HTPASSWD@|\"$ABS/.htpasswd\"|" "$HIER/htaccess" > "$TMP/.htaccess"
cat > "$TMP/hoch" <<EOF
put "$TMP/.htaccess" "$ORDNER/.htaccess"
put "$TMP/.htpasswd" "$ORDNER/.htpasswd"
put "$HIER/historie.php" "$ORDNER/historie.php"
put "$HIER/../index.html" "$ORDNER/index.html"
EOF
sftp_run "$TMP/hoch"

# 5. Kontrolle: ohne Anmeldung muss der Server mit 401 antworten
CODE=$(curl -s -o /dev/null --max-time 20 -w '%{http_code}' "$URL/" || true)
if [ "$CODE" = 401 ]; then
  echo "Hochgeladen. Der Passwortschutz ist aktiv."
else
  echo "Hochgeladen, aber $URL/ antwortet ohne Anmeldung mit $CODE statt 401. Bitte prüfen." >&2
  [ "$CODE" = 500 ] && echo "500 heißt meist: der Server erlaubt eine Zeile der .htaccess nicht." >&2
fi
case "$URL" in
  https://*) ;;
  *) echo "Achtung: ohne https wird das Passwort unverschlüsselt übertragen." >&2 ;;
esac
echo "Zur Kontrolle im Browser $URL/historie.php öffnen: nach der Anmeldung erscheint {\"user\":\"$NUTZER\", ...}."
