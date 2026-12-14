import { ref, type Ref } from 'vue'
import { useUnsavedChanges } from './useUnsavedChanges'

/**
 * A form edited in a dialog over a list: open with the values it starts from,
 * null while closed. Closing it (Cancel, Escape, the backdrop) or leaving the
 * page with changes in it asks first. While a save is out the dialog stays
 * open, so the answer always lands on the form it was sent from.
 *
 * @param message - What would be lost: "Your changes to this deck haven't been
 * saved and will be lost."
 */
export function useEditDialog<Form extends object>(message: string) {
  const form = ref(null) as Ref<Form | null>
  const saving = ref(false)
  let opened = ''

  const { confirmDiscard } = useUnsavedChanges(
    () => form.value !== null && JSON.stringify(form.value) !== opened,
    message,
  )

  function open(values: Form): void {
    form.value = values
    opened = JSON.stringify(values)
  }

  async function close(): Promise<void> {
    if (!saving.value && (await confirmDiscard())) {
      form.value = null
    }
  }

  /** Send the form, and close the dialog if `send` says it was saved. */
  async function save(send: (form: Form) => Promise<boolean>): Promise<void> {
    if (form.value === null || saving.value) {
      return
    }
    saving.value = true
    try {
      if (await send(form.value)) {
        form.value = null
      }
    } finally {
      // Even when `send` throws: while this is set the dialog can't be closed.
      saving.value = false
    }
  }

  return { form, saving, open, close, save }
}
