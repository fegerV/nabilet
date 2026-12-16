import { afterEach, describe, expect, it } from 'vitest'
import RequiredReporter from '../e2e/required-reporter'
import type { FullResult, TestCase, TestResult } from '@playwright/test/reporter'

const original = process.env.E2E_REQUIRED
afterEach(() => {
  if (original === undefined) delete process.env.E2E_REQUIRED
  else process.env.E2E_REQUIRED = original
})
function result(reporter: RequiredReporter, tag: string, status = 'passed', retry = 0) {
  reporter.onTestEnd({ title: tag, expectedStatus: 'passed' } as TestCase, { status, retry } as TestResult)
}
describe('mandatory hosting acceptance result', () => {
  it.each(['empty', 'filtered', 'skipped', 'retried'])('rejects a green Playwright result when %s', mode => {
    process.env.E2E_REQUIRED = '1'
    const reporter = new RequiredReporter()
    if (mode !== 'empty') result(reporter, '@purchase')
    if (mode === 'skipped') result(reporter, '@upgrade', 'skipped')
    if (mode === 'retried') result(reporter, '@upgrade', 'passed', 1)
    expect(reporter.onEnd({ status: 'passed' } as FullResult)).toEqual({ status: 'failed' })
  })
  it('accepts both promises only after their execution', () => {
    process.env.E2E_REQUIRED = '1'
    const reporter = new RequiredReporter()
    result(reporter, '@purchase')
    result(reporter, '@upgrade')
    result(reporter, '@oauth')
    result(reporter, '@organizer')
    expect(reporter.onEnd({ status: 'passed' } as FullResult)).toBeUndefined()
  })
})
