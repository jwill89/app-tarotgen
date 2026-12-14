import { nextTick, ref, type Ref } from 'vue'
import { fieldErrors, type ApiResult } from './apiClient'

/**
 * What is wrong with a form, each message where it applies: beside its field
 * for one the form can place, and beside the button for the rest. The page
 * checks what it can before sending; the server's refusal shows the same way.
 *
 * @param ids - The id of each field's control, by the name the API gives the
 * field, in the order they are on the page: a form that can't be sent takes the
 * reader to the first one to fix.
 */
export function useFormErrors<Field extends string>(ids: Record<Field, string>) {
  const errors = ref({}) as Ref<Partial<Record<Field, string>>>
  const formError = ref('')

  const fields = Object.keys(ids) as Field[]
  const isField = (name: string): name is Field => Object.hasOwn(ids, name)

  function focusFirst(): void {
    const first = fields.find((field) => errors.value[field])
    if (first !== undefined) {
      void nextTick(() => document.getElementById(ids[first])?.focus())
    }
  }

  function clearErrors(): void {
    errors.value = {}
    formError.value = ''
  }

  /** Show what is missing: each field's message, or `false` for one that is fine. Returns whether all are. */
  function check(found: Partial<Record<Field, string | false>>): boolean {
    clearErrors()
    for (const field of fields) {
      const message: string | false | undefined = found[field]
      if (message) {
        errors.value[field] = message
      }
    }
    focusFirst()
    return Object.keys(errors.value).length === 0
  }

  /** Show why the server refused the form. */
  function showRefusal(result: Extract<ApiResult<unknown>, { ok: false }>): void {
    clearErrors()
    const listed = fieldErrors(result.data)
    for (const { location, message } of listed) {
      const field = location.replace(/^body\./, '')
      if (isField(field)) {
        errors.value[field] = message
      }
    }
    // Said once: beside the button only when some of it has no field to sit by.
    const placed = Object.keys(errors.value).length
    if (placed === 0 || placed < listed.length) {
      formError.value = result.error
    }
    focusFirst()
  }

  /** What a field's control needs to be named by its message: bind it on the control. */
  function control(field: Field) {
    const invalid = errors.value[field] !== undefined
    return {
      id: ids[field],
      'aria-invalid': invalid ? ('true' as const) : undefined,
      'aria-describedby': invalid ? `${ids[field]}-error` : undefined,
    }
  }

  return { errors, formError, check, showRefusal, clearErrors, control }
}
