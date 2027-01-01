#!/usr/bin/env bash
# Test émulateur : l'appareil photo s'ouvre depuis « Ajouter du matériel », et le PDF se crée et se partage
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
timeout 60 python3 scripts/cdp_eval.py "localStorage.setItem('punch.v1', JSON.stringify({setupSeen:true, seenIntro:true, settings:{company:{name:'Rénovations Tremblay'}}, clients:[{id:'a',name:'Client A',rate:45,isDefault:true}], entries:[{id:'e1',clientId:'a',clientName:'Client A',rate:45,start:Date.now()-26*3600e3,end:Date.now()-22*3600e3,material:20,materials:[{amount:20,note:'Vis',at:Date.now()-23*3600e3}]}]})); location.reload(); 'ok'"
sleep 8; ensure_app
timeout 60 python3 scripts/cdp_eval.py "punchIn('a').then(()=>{openAddMat(); return 'ok'})"
sleep 3
adb exec-out screencap -p > out/1-ajout.png
timeout 60 python3 scripts/ui_tap.py "Prendre une photo" || true
sleep 6
adb exec-out screencap -p > out/2-appareil.png
adb shell dumpsys activity activities | grep -E "(mResumedActivity|topResumedActivity)" > out/camera-activite.txt
adb shell input keyevent KEYCODE_BACK; sleep 3; ensure_app
timeout 60 python3 scripts/cdp_eval.py "closeSheet(); go('history'); histPeriod='all'; histClient='a'; renderHistory(); pdfReport().then(()=> 'lancé')"
sleep 8
adb exec-out screencap -p > out/3-partage-pdf.png
adb shell dumpsys activity activities | grep -E "(mResumedActivity|topResumedActivity)" > out/pdf-activite.txt
adb shell run-as $PKG ls -la cache/ > out/cache.txt 2>&1 || true
adb shell input keyevent KEYCODE_BACK; sleep 2; ensure_app
timeout 60 python3 scripts/cdp_eval.py "JSON.stringify({pdfBytes: window.__lastPdf ? Math.round(window.__lastPdf.length*0.75) : 0, toast: document.getElementById('toast').textContent})" > out/pdf-etat.txt || true
adb logcat -d | grep -iE "AndroidRuntime|FATAL|Capacitor/Console|Filesystem|Share" | grep -v "Handling local" | tail -60 > out/logcat-app.txt
exit 0
