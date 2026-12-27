@echo off
set E2E_BASE_URL=https://daragent.ru
set E2E_BROWSER_CHANNEL=chrome
set E2E_REQUIRED=1
cd /d C:\Project\nabilet
echo Running playwright test...
call npm.cmd run e2e -- tests/e2e/oauth-connection.spec.ts --grep "OAuth metadata" --headless=new