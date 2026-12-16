import { describe, expect, it, vi } from 'vitest'
import { nextTick, reactive } from 'vue'
import { useBlurValidation } from '../../composables/kscw/useBlurValidation.js'

const setup = (field: Record<string, unknown> = { id: 'f1', type: 'text' }, strategyOn = true) => {
  const errors: Record<string, string[]> = { other: ['x'] }
  const form: any = reactive({
    f1: '',
    errors: {
      all: () => ({ ...errors }),
      set: (e: Record<string, string[]>) => { for (const k of Object.keys(errors)) delete errors[k]; Object.assign(errors, e) },
    },
    validate: vi.fn(async () => {
      for (const k of Object.keys(errors)) delete errors[k] // like vForm.startProcessing
      errors.f1 = ['bad']
      throw new Error('422')
    }),
  })
  const manager: any = {
    form,
    config: { value: { slug: 's' } },
    state: { isProcessing: false },
    strategy: { value: { validation: { validateOnNextPage: strategyOn } } },
  }
  return { form, errors, ...useBlurValidation(() => field, () => manager) }
}

describe('useBlurValidation', () => {
  it('stays quiet for a field the respondent never changed', async () => {
    const { form, validateOnBlur } = setup()
    await validateOnBlur()
    expect(form.validate).not.toHaveBeenCalled()
  })

  it('validates only that field after a change and keeps other errors', async () => {
    const { form, errors, validateOnBlur } = setup()
    form.f1 = 'abc'
    await nextTick()
    await validateOnBlur()
    expect(form.validate).toHaveBeenCalledWith('POST', '/forms/s/answer', {}, ['f1'])
    expect(errors).toEqual({ other: ['x'], f1: ['bad'] })
  })

  it('does nothing in builder preview (no validation strategy) or for payment fields', async () => {
    const a = setup({ id: 'f1', type: 'text' }, false)
    a.form.f1 = 'a'; await nextTick(); await a.validateOnBlur()
    const b = setup({ id: 'f1', type: 'payment' })
    b.form.f1 = 'a'; await nextTick(); await b.validateOnBlur()
    expect(a.form.validate).not.toHaveBeenCalled()
    expect(b.form.validate).not.toHaveBeenCalled()
  })
})
