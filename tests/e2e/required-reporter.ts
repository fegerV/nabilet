import type { FullResult, Reporter, TestCase, TestResult } from '@playwright/test/reporter'

/** A green process must prove both promises, not only discover their files. */
export default class RequiredReporter implements Reporter {
  private passed = new Set<string>()
  private invalid = false
  onTestEnd(test: TestCase, result: TestResult) {
    if (!process.env.E2E_REQUIRED) return
    if (result.status !== 'passed' || result.retry !== 0 || test.expectedStatus !== 'passed') this.invalid = true
    for (const tag of ['@purchase', '@upgrade', '@oauth', '@organizer']) {
      if (test.title.includes(tag) && result.status === 'passed') this.passed.add(tag)
    }
  }
  onEnd(result: FullResult) {
    if (process.env.E2E_REQUIRED && (this.invalid || this.passed.size !== 4 || result.status !== 'passed')) {
      console.error('Required hosting acceptance failed: @purchase, @upgrade, @oauth and @organizer must pass without skips/retries.')
      return { status: 'failed' as const }
    }
  }
}
