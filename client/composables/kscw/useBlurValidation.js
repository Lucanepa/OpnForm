import { watch } from 'vue'

// Fields the server cannot sensibly validate one at a time.
const SKIP_TYPES = new Set(['payment', 'files', 'signature', 'captcha'])

/**
 * KSCW fork: inline validation when the respondent leaves a field (blur), not per keystroke.
 * Asks the API to validate just that field (same precognition call the "Next" button uses),
 * so messages are the server's own, in the form's language. Only runs for a field the
 * respondent actually changed, so tabbing through an empty form stays quiet.
 * Errors on other fields are kept; a network error is ignored (submit validates anyway).
 *
 * @param {() => object|null} getField
 * @param {() => object} getFormManager
 */
export function useBlurValidation(getField, getFormManager) {
  let changed = false
  let latest = 0

  watch(
    () => {
      const field = getField()
      return field?.id ? getFormManager()?.form?.[field.id] : undefined
    },
    (now, before) => {
      if (before !== undefined || now !== undefined) changed = true
    },
  )

  const validateOnBlur = async () => {
    const field = getField()
    const manager = getFormManager()
    const form = manager?.form
    if (import.meta.server || !changed || !field?.id || !form?.validate) return
    if (field.type?.startsWith('nf-') || SKIP_TYPES.has(field.type)) return
    // Email fields with the Wiedisync member check already have their own live check
    if (field.wiedisync_lookup) return
    if (!manager.strategy?.value?.validation?.validateOnNextPage) return
    const slug = manager.config?.value?.slug
    if (!slug || manager.state?.isProcessing) return

    const run = ++latest
    const others = { ...form.errors.all() }
    delete others[field.id]
    try {
      await form.validate('POST', `/forms/${slug}/answer`, {}, [field.id])
    } catch {
      // the error is already on form.errors for this field; anything else is ignored
    }
    if (run !== latest) return
    // validate() clears every error first; put the other fields' errors back
    const own = form.errors.all()
    form.errors.set({ ...others, ...own })
  }

  return { validateOnBlur }
}
