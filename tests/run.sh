#!/usr/bin/env bash
# run.sh <panel> [part ...]: every test of Automation on a test panel with the extension installed (byteprint-all, byteprint-live1 ...).
# Takes away only what it made. Parts: units web more zone words plans waits silent folders zrzur big rules bot.
# All of them can take longer than one turn of 20 minutes: give the parts in two calls then. Never point it at a panel people use.
set -u; cd "$(dirname "$0")"; export MSYS_NO_PATHCONV=1
panel=${1:?which panel, e.g. byteprint-all}; shift; box=$panel-panel-1
parts=${*:-units web more zone words plans waits silent folders zrzur big rules bot}
dir=/tmp/automation-run$$-$RANDOM
bad=0
say() { echo "$*"; }
inside() { local most=$1; shift; docker exec -w "$dir" "$box" timeout "$most" php "$@" 2>&1; }
docker exec "$box" php -v >/dev/null 2>&1 || { say "setup: the panel $box does not answer"; exit 1; }
docker exec "$box" test -d /app/extensions/automation || { say "setup: Automation is not installed on $panel"; exit 1; }
tidy() {
    docker exec "$box" rm -rf "$dir"
}
trap 'tidy; exit 143' INT TERM HUP
docker exec "$box" mkdir -p "$dir" && tar -C .. --exclude=./node_modules --exclude=./.git --exclude=./art --exclude=./dist --exclude=./.dev -cf - . | docker exec -i "$box" tar -C "$dir" -xf - || { say "setup: the files could not be copied"; tidy; exit 1; }
# One line for each part: what it counted, and only an exit code of 0 with nothing wrong is right.
told() { # <part> <code> <output>
    local end
    end=$(echo "$3" | grep -E '^([0-9]+ (asked|checked), (all as wanted|all right|[0-9]+ wrong)|[0-9]+ of [0-9]+ wrong\.?|[Aa]ll [0-9]+ right\.?|[0-9]+ (right|fine)\.?|[0-9]+ words.*)$|Tests +[0-9]+ (passed|failed)' | tail -n 1)
    if [ "$2" = 0 ] && [ -n "$end" ] && ! echo "$end" | grep -qE '[1-9][0-9]* wrong|of [0-9]+ wrong|failed' && ! echo "$3" | grep -q '^WRONG'; then
        say "$1: $(echo "$end" | grep -oE '[0-9]+' | head -n 1) right"
    elif [ -n "$end" ]; then
        say "$1: WRONG, $end"; echo "$3" | grep -E '^ *WRONG' | head -n 8; bad=1
    else
        say "$1: did not run to the end (code $2)"; echo "$3" | grep '^WRONG' | head -n 8; echo "$3" | grep -v '^ *$' | tail -n 8; bad=1
    fi
    echo "$3" | grep -E 'was not tried' | sed "s/^/$1: skipped, /"
}
for part in $parts; do
    case $part in
        units | web | more | zone | plans | waits | silent | folders | zrzur | big) out=$(inside 600 "tests/$part.php"); told $part $? "$out" ;;
        words)
            if command -v node >/dev/null; then out=$(cd .. && node tests/keys.mjs 2>&1); code=$?
                [ "$code" = 0 ] && say "words: every one of the page and the PHP exists" || { say "words: WRONG"; echo "$out" | tail -n 8; bad=1; }
            else say "words: skipped, there is no node on this computer"; fi ;;
        rules) out=$(inside 2700 tests/rules.php); told rules $? "$out" ;;
        bot)
            if docker exec "$box" test -f /app/extensions/zrzurbot/php/Prefs.php; then out=$(inside 600 tests/bot.php); told bot $? "$out"
            else say "bot: skipped, no Zrzur Bot with the notification contract is installed on $panel (the stand-in runs in the part zrzur)"; fi ;;
        *) say "$part: there is no such part"; bad=1 ;;
    esac
done
tidy
exit $bad
