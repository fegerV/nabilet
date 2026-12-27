@echo off
set E2E_BASE_URL=https://daragent.ru
set E2E_BROWSER_CHANNEL=chrome
rem Do NOT set E2E_REQUIRED to avoid needing all hosting vars
cd /d C:\Project\nabilet
echo Running E2E test...
npx playwright test tests/e2e/oauth-connection.spec.ts --grep "ChatGPT OAuth flow in real browser" 2>&1
echo.
echo Done.
timeout /t 5 /nobreak > nul