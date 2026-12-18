import { randomBytes } from 'node:crypto'
import { test, expect } from '@playwright/test'
import { watchForBreakage } from './breakage.ts'

/**
 * Signing up, end to end on the built app and the real API: the account has no
 * password until its owner opens the emailed link and chooses one. The run has no
 * mail server, so the page shows the link itself, as it does in development.
 */
test('a newcomer signs up, chooses a password from the link, and signs in', async ({ page }) => {
  const problems = watchForBreakage(page)
  const id = randomBytes(4).toString('hex')
  const email = `newcomer-${id}@example.test`
  const password = randomBytes(12).toString('hex')

  await page.goto('/register')
  await expect(page.getByLabel(/password/i)).toHaveCount(0)
  await page.getByLabel('Email').fill(email)
  await page.getByRole('textbox', { name: 'Display Name' }).fill(`Newcomer ${id}`)
  await page.getByRole('button', { name: 'Create Account' }).click()

  await page.getByRole('link', { name: 'Activate my account' }).click()
  await page.getByLabel('Password', { exact: true }).fill(password)
  await page.getByLabel('Confirm Password').fill(password)
  await page.getByRole('button', { name: 'Activate Account' }).click()
  await page.getByRole('link', { name: 'Log In' }).last().click()

  await page.getByLabel('Email').fill(email)
  await page.getByLabel('Password').fill(password)
  await page.getByRole('button', { name: 'Log In' }).click()
  await expect(page).not.toHaveURL(/\/login/)

  expect(problems).toEqual([])
})
