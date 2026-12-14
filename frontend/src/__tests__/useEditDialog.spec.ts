import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest'
import { defineComponent } from 'vue'
import { flushPromises } from '@vue/test-utils'
import { useEditDialog } from '@/composables/useEditDialog'
import { cleanup } from './helpers/app'
import { answerConfirm, confirmDialog, mountPage, resetPageState } from './helpers/page'

// Closing, leaving and saving as a page has them are in AdminDecksView's and
// AdminSpecialCardsView's specs.
async function mountDialog() {
  let held: ReturnType<typeof useEditDialog<{ name: string }>> | undefined
  const Page = defineComponent({
    setup() {
      held = useEditDialog<{ name: string }>('It will be lost.')
      return () => null
    },
  })
  await mountPage(Page, { path: '/admin/decks' })
  if (!held) {
    throw new Error('Not mounted')
  }
  return held
}

describe('useEditDialog', () => {
  beforeEach(() => {
    resetPageState()
    // No RouterView here for the leave guard to watch, which vue-router warns about.
    vi.spyOn(console, 'warn').mockImplementation(() => {})
  })
  afterEach(cleanup)

  it('keeps the form, and can be saved or closed again, after a save that broke', async () => {
    const dialog = await mountDialog()
    dialog.open({ name: 'Thoth' })
    dialog.form.value = { name: 'Thoth, 2nd ed.' }

    await expect(dialog.save(() => Promise.reject(new Error('Unreadable')))).rejects.toThrow(
      'Unreadable',
    )
    expect(dialog.saving.value).toBe(false)
    expect(dialog.form.value).toEqual({ name: 'Thoth, 2nd ed.' })

    const again = vi.fn(() => Promise.resolve(false))
    await dialog.save(again)
    expect(again).toHaveBeenCalledWith({ name: 'Thoth, 2nd ed.' })

    const closing = dialog.close()
    await flushPromises()
    expect(confirmDialog()?.textContent).toContain('It will be lost.')
    await answerConfirm('confirm')
    await closing
    expect(dialog.form.value).toBeNull()
  })
})
