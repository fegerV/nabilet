import type { Reporter, TestCase, TestResult } from '@playwright/test/reporter'
import { mkdirSync, writeFileSync, appendFileSync } from 'node:fs'
import path from 'node:path'

/**
 * Машиночитаемый QA-отчёт staging.
 *
 * Одна запись на каждый тест: идентификатор (`qa-id`), commit SHA проверяемого
 * кода, URL страницы, ожидаемый и фактический результат, ссылки на screenshot
 * и trace. Метаданные тест прикладывает через `qaMeta()` (вложение `qa-meta`)
 * или аннотации `qa-id` / `qa-url` / `qa-expected` / `qa-actual`.
 *
 * Отчёт используется и в `scripts/qa/create-github-issues.mjs` (дедупликация
 * дефектов по отпечатку), и в `scripts/qa/merge-qa-report.php`.
 */
interface QAMeta {
  id?: string
  url?: string
  expected?: string
  actual?: string
}

interface QAEntry {
  id: string
  title: string
  file: string
  commit: string
  mode: string
  url: string
  expected: string
  actual: string
  status: 'passed' | 'failed' | 'skipped' | 'timedOut' | 'interrupted'
  duration_ms: number
  error: string
  screenshots: Array<{ file: string; url: string }>
  traces: Array<{ file: string; url: string }>
  run_url: string
}

/**
 * Обрезает секретные значения из строк отчёта: JWT, OAuth-токены, длинные
 * hex/base64-строки, приватные ключи и параметры code/token/assertion.
 * Отчёт не должен содержать ни одного секрета, даже если ошибка пришла из
 * сообщения Playwright с URL или телом ответа.
 */
function sanitize(value: string): string {
  return String(value ?? '')
    .replace(/-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z ]*PRIVATE KEY-----/g, '[redacted-key]')
    .replace(/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/g, '[redacted-jwt]')
    .replace(/(?:mcp_at_|mcp_rt_)[A-Za-z0-9_-]{8,}/g, '[redacted-token]')
    .replace(/\b[A-Fa-f0-9]{32,}\b/g, '[redacted-token]')
    .replace(/([?&](?:code|code_verifier|client_assertion|refresh_token|access_token|token|state)=)[^&\s]+/gi, '$1[redacted]')
    .replace(/((?:access_token|refresh_token|client_assertion|code_verifier|code)["']?\s*[:=]\s*["']?)[^"'&\s,}]+/gi, '$1[redacted]')
}

function annotation(test: TestCase, type: string): string {
  const found = test.annotations.filter((a) => a.type === type)
  return found.length > 0 ? String(found[found.length - 1].description ?? '') : ''
}

export default class QAReporter implements Reporter {
  private entries: QAEntry[] = []
  private startedAt = new Date().toISOString()

  onBegin(): void {
    this.startedAt = new Date().toISOString()
  }

  onTestEnd(test: TestCase, result: TestResult): void {
    const commit = process.env.QA_COMMIT_SHA || ''
    const mode = process.env.QA_MODE || ''
    const runUrl = process.env.GITHUB_SERVER_URL && process.env.GITHUB_REPOSITORY && process.env.GITHUB_RUN_ID
      ? `${process.env.GITHUB_SERVER_URL}/${process.env.GITHUB_REPOSITORY}/actions/runs/${process.env.GITHUB_RUN_ID}`
      : ''

    let meta: QAMeta = {}
    for (const attachment of result.attachments) {
      if (attachment.name === 'qa-meta' && attachment.body) {
        try {
          meta = { ...meta, ...(JSON.parse(attachment.body.toString('utf8')) as QAMeta) }
        } catch {
          /* битое вложение не должно ломать отчёт */
        }
      }
    }

    const screenshots: Array<{ file: string; url: string }> = []
    const traces: Array<{ file: string; url: string }> = []
    for (const attachment of result.attachments) {
      if (!attachment.path) continue
      const file = path.basename(attachment.path)
      const record = { file, url: runUrl ? `${runUrl}#artifacts` : attachment.path }
      if (attachment.name === 'trace' || file.endsWith('.zip')) {
        traces.push(record)
      } else if (attachment.contentType.startsWith('image/') || attachment.name.startsWith('screenshot')) {
        screenshots.push(record)
      }
    }

    const error = result.error?.message ? sanitize(result.error.message.split('\n').slice(0, 12).join('\n')) : ''
    const id = meta.id || annotation(test, 'qa-id') || `${test.parent.title} / ${test.title}`
    const url = meta.url || annotation(test, 'qa-url') || process.env.QA_BASE_URL || process.env.STAGING_URL || ''
    const expected = sanitize(meta.expected || annotation(test, 'qa-expected') || 'сценарий завершается без ошибок')
    const actual = sanitize(meta.actual || annotation(test, 'qa-actual')
      || (result.status === 'passed' ? 'совпадает с ожидаемым' : (error || result.status)))

    this.entries.push({
      id,
      title: test.title,
      file: test.location.file,
      commit,
      mode,
      url,
      expected,
      actual,
      status: result.status,
      duration_ms: result.duration,
      error,
      screenshots,
      traces,
      run_url: runUrl,
    })
  }

  onEnd(): void {
    const out = process.env.QA_REPORT_PATH || 'qa-report.json'
    const passed = this.entries.filter((e) => e.status === 'passed').length
    const failed = this.entries.filter((e) => e.status === 'failed' || e.status === 'timedOut').length
    const report = {
      format: 'nabilet-qa-report-v1',
      generated_at: new Date().toISOString(),
      started_at: this.startedAt,
      commit: process.env.QA_COMMIT_SHA || '',
      mode: process.env.QA_MODE || '',
      base_url: process.env.QA_BASE_URL || process.env.STAGING_URL || '',
      summary: { total: this.entries.length, passed, failed, skipped: this.entries.length - passed - failed },
      tests: this.entries,
    }
    mkdirSync(path.dirname(path.resolve(out)), { recursive: true })
    writeFileSync(out, JSON.stringify(report, null, 2) + '\n', 'utf8')

    const summaryFile = process.env.GITHUB_STEP_SUMMARY
    if (summaryFile) {
      const lines = [
        '## Staging QA report',
        '',
        `- mode: \`${report.mode}\``,
        `- commit: \`${report.commit}\``,
        `- tests: ${passed}/${this.entries.length} passed, ${failed} failed`,
        '',
        '| ID | Status | URL | Expected | Actual | Screenshot / Trace |',
        '|---|---|---|---|---|---|',
      ]
      for (const e of this.entries) {
        const links = [
          ...e.screenshots.map((s) => `[screenshot](${s.url})`),
          ...e.traces.map((t) => `[trace](${t.url})`),
        ].join(' ')
        lines.push(`| \`${e.id}\` | ${e.status} | ${e.url} | ${e.expected.replace(/\|/g, '\\|')} | ${e.actual.replace(/\|/g, '\\|').slice(0, 200)} | ${links} |`)
      }
      appendFileSync(summaryFile, lines.join('\n') + '\n', 'utf8')
    }
  }

  printsToStdio(): boolean {
    return false
  }
}
