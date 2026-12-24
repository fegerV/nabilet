#!/usr/bin/env node
/**
 * Создание GitHub Issues по воспроизводимым дефектам из QA-отчёта
 * без дублирования уже известных ошибок.
 *
 *   GH_TOKEN=... node scripts/qa/create-github-issues.mjs \
 *     --report qa-report.json [--repo owner/name] [--dry-run] [--max 10] \
 *     [--build-number=N] [--run-url=<deploy run url>]
 *
 * Дедупликация: каждое созданное issue несёт маркер
 * `<!-- nabilet-qa-fingerprint:<sha256> -->`, где отпечаток считается по
 * идентификатору теста + нормализованному сообщению об ошибке. Перед созданием
 * читаются ВСЕ issue (open + closed) репозитория; уже известный отпечаток
 * пропускается. При отсутствии токена скрипт ничего не создаёт и честно
 * сообщает об этом (без «тихого успеха»).
 *
 * В тело issue включены: commit SHA, номер development-сборки, URL страницы,
 * ожидаемый/фактический результат, фрагмент лога ошибки, ссылки на QA-отчёт,
 * скриншоты/трассировки, артефакты запуска и команда точного повтора теста.
 */
import { createHash } from 'node:crypto'
import { readFileSync, writeFileSync } from 'node:fs'

const args = process.argv.slice(2)
function arg(name, fallback = '') {
  const i = args.indexOf(name)
  return i >= 0 && i + 1 < args.length ? args[i + 1] : fallback
}
const reportPath = arg('--report', 'qa-report.json')
const repo = arg('--repo', process.env.GITHUB_REPOSITORY || '')
const dryRun = args.includes('--dry-run')
const maxIssues = Math.max(1, Number(arg('--max', '10')) || 10)
const token = process.env.GH_TOKEN || process.env.GITHUB_TOKEN || ''
const buildNumber = arg('--build-number', process.env.QA_BUILD_NUMBER || '')
const deployRunUrl = arg('--run-url', process.env.QA_DEPLOY_RUN_URL || '')

const api = 'https://api.github.com'
async function github(path, init = {}) {
  const res = await fetch(`${api}${path}`, {
    ...init,
    headers: {
      Accept: 'application/vnd.github+json',
      'X-GitHub-Api-Version': '2022-11-28',
      'User-Agent': 'nabilet-staging-qa/1',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...(init.headers || {}),
    },
  })
  if (!res.ok) {
    throw new Error(`GitHub API ${path}: ${res.status} ${(await res.text()).slice(0, 500)}`)
  }
  return res.json()
}

function fingerprint(entry) {
  const normalize = (s) => String(s || '')
    .replace(/\d{10,}/g, '<ts>')
    .replace(/[a-f0-9]{40}/g, '<sha>')
    .replace(/\s+/g, ' ')
    .trim()
    .toLowerCase()
    .slice(0, 400)
  const base = `${entry.id}|${normalize(entry.error || entry.actual)}|${normalize(entry.url)}`
    .replace(new RegExp(repo.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'g'), '<repo>')
  return createHash('sha256').update(base).digest('hex').slice(0, 16)
}

const report = JSON.parse(readFileSync(reportPath, 'utf8'))
const failed = (report.tests || []).filter((t) => ['failed', 'timedOut', 'unexpected'].includes(t.status))
const result = {
  generated_at: new Date().toISOString(),
  commit: report.commit || '',
  build_number: buildNumber,
  repo,
  failed: failed.length,
  created: [],
  skipped_existing: [],
  dry_run: dryRun,
  token_present: Boolean(token),
  error: '',
}

const existing = new Map()
if (token && repo && !dryRun) {
  for (let page = 1; page <= 10; page += 1) {
    const issues = await github(`/repos/${repo}/issues?state=all&per_page=100&page=${page}`)
    if (!Array.isArray(issues) || issues.length === 0) break
    for (const issue of issues) {
      const m = String(issue.body || '').match(/<!-- nabilet-qa-fingerprint:([a-f0-9]{16}) -->/)
      if (m) existing.set(m[1], issue.number)
    }
    if (issues.length < 100) break
  }
}

for (const entry of failed) {
  if (result.created.length >= maxIssues) break
  const fp = fingerprint(entry)
  if (existing.has(fp)) {
    result.skipped_existing.push({ id: entry.id, fingerprint: fp, issue: existing.get(fp) })
    continue
  }
  const runUrl = entry.run_url || deployRunUrl || ''
  const artifactsUrl = runUrl ? `${runUrl}#artifacts` : ''
  const links = [
    ...(entry.screenshots || []).map((s) => `- screenshot: ${s.file || 'screenshot'} — ${s.url || artifactsUrl}`),
    ...(entry.traces || []).map((t) => `- trace: ${t.file || 'trace'} — ${t.url || artifactsUrl}`),
  ].filter((l) => !l.endsWith(' — ')).join('\n')
  const rerun = [
    '',
    '### Повтор одного теста',
    '',
    'Запустите workflow `Staging QA` (`workflow_dispatch`) с параметром',
    `\`rerun_test\` = \`${entry.id}\` (или запустите локально:`,
    `\`npx playwright test --config=playwright.staging.config.ts --grep "${entry.id}"\`).`,
  ].join('\n')
  const body = [
    `<!-- nabilet-qa-fingerprint:${fp} -->`,
    '',
    'Автоматически зафиксировано staging-QA. Проверьте воспроизводимость на staging перед исправлением.',
    '',
    `- test id: \`${entry.id}\``,
    `- commit: \`${entry.commit || report.commit || ''}\``,
    buildNumber ? `- staging build: \`${buildNumber}\`` : '',
    `- mode: \`${entry.mode || report.mode || ''}\``,
    `- page URL: ${entry.url || ''}`,
    `- expected: ${entry.expected || ''}`,
    `- actual: ${(entry.actual || '').slice(0, 2000)}`,
    runUrl ? `- run: ${runUrl}` : '',
    artifactsUrl ? `- QA report / logs / screenshots / traces: ${artifactsUrl} (artifact \`qa-report-${entry.commit || report.commit || ''}\`)` : '',
    links,
    '',
    '### Лог ошибки',
    '',
    '```text',
    (entry.error || entry.actual || '').slice(0, 3000),
    '```',
    rerun,
  ].filter(Boolean).join('\n')

  const title = `[QA staging] ${entry.id}: ${String(entry.title || entry.actual || '').slice(0, 100)}`
  if (dryRun || !token || !repo) {
    result.created.push({ id: entry.id, fingerprint: fp, issue: null, would_create: true, title })
    continue
  }
  try {
    const created = await github(`/repos/${repo}/issues`, {
      method: 'POST',
      body: JSON.stringify({ title, body, labels: ['qa', 'staging'] }),
    })
    existing.set(fp, created.number)
    result.created.push({ id: entry.id, fingerprint: fp, issue: created.number, url: created.html_url })
  } catch (e) {
    result.error = e instanceof Error ? e.message : String(e)
    break
  }
}

writeFileSync('qa-issues.json', JSON.stringify(result, null, 2) + '\n', 'utf8')
if (process.env.GITHUB_STEP_SUMMARY) {
  const lines = [
    '## Staging QA — GitHub Issues',
    '',
    `- failed tests: ${result.failed}`,
    `- created issues: ${result.created.filter((c) => c.issue).length}`,
    `- already known (skipped): ${result.skipped_existing.length}`,
    dryRun ? '- dry run: issues не создавались' : '',
    result.error ? `- error: ${result.error}` : '',
  ].filter(Boolean)
  writeFileSync(process.env.GITHUB_STEP_SUMMARY, lines.join('\n') + '\n', { flag: 'a' })
}
console.log(JSON.stringify(result, null, 2))
process.exit(result.error ? 1 : 0)
