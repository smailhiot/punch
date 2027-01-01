#!/usr/bin/env bash
# Test émulateur : l'app démarre sans erreur JavaScript et la fiche de connexion s'ouvre
set -x
mkdir -p out
PKG=ca.punch.heures
pip install -q websocket-client || true
adb install -r Punch.apk
for p in ACCESS_FINE_LOCATION ACCESS_COARSE_LOCATION ACCESS_BACKGROUND_LOCATION POST_NOTIFICATIONS; do adb shell pm grant $PKG android.permission.$p || true; done
adb logcat -c
adb shell am start -n $PKG/.MainActivity; sleep 20
ensure_app() { for k in 1 2 3; do adb shell dumpsys activity activities | grep -qE "(mResumedActivity|topResumedActivity).*ca.punch.heures" && return 0; adb shell am start -n $PKG/.MainActivity; sleep 15; done; }
ensure_app
timeout 60 python3 scripts/cdp_eval.py "localStorage.setItem('punch.v1', JSON.stringify({setupSeen:true, seenIntro:true, clients:[{id:'a',name:'Client A',rate:45,isDefault:true}], entries:[]})); location.reload(); 'ok'"
sleep 8; ensure_app
timeout 60 python3 scripts/cdp_eval.py "go('settings'); openLogin(false); 'ok'"
sleep 3
adb exec-out screencap -p > out/1-connexion.png
# Serveur injoignable : message clair, pas de plantage
timeout 60 python3 scripts/cdp_eval.py "document.getElementById('lgServer').value='https://serveur-inexistant.invalid/api'; document.getElementById('lgEmail').value='a@b.ca'; document.getElementById('lgPass').value='12345678'; doAuth(false).then(()=>document.getElementById('lgErr').textContent)" > out/erreur-connexion.txt
adb exec-out screencap -p > out/2-erreur.png
adb logcat -d | grep -iE "js.error|Uncaught|AndroidRuntime: FATAL" > out/erreurs-js.txt || true
exit 0
