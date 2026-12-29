#!/bin/sh
# deploy/systemd/*.timer o'rnini bosadi. flock: oldingisi tugamagan bo'lsa yangisi boshlanmaydi.
run() {
    name=$(echo "$*" | tr '/ ' '__')
    flock -n "/tmp/$name.lock" php /app/yii "$@" &
}

while true; do
    sleep $((60 - $(date +%s) % 60))
    now=$(date +%H:%M)
    minute=$(date +%M)

    run police-check/eai
    run police-check/gross
    run police-check/uzbekinvest

    # HEALTH_ARGS=--passiveOnly=1: provayderlarga test so'rovi/login qilinmaydi (login buzuq bo'lsa akkaunt
    # bloklanmasligi uchun).
    case "$minute" in *[05]) run health/check ${HEALTH_ARGS:-} ;; esac
    [ "$now" = "05:00" ] && run reminder/check-uninsured
    [ "$now" = "09:00" ] && run reminder/expiry-check
done
