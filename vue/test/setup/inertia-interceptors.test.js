import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const listeners = {}

vi.mock('@inertiajs/vue3', () => ({
  router: { on: (name, callback) => { listeners[name] = callback } },
}))
vi.mock('@/store', () => ({ default: { commit: vi.fn(), state: {} } }))
vi.mock('@/utils/authRedirect', () => ({ redirectToLoginFullPage: vi.fn() }))
vi.mock('@/utils/locale', () => ({ getCurrentLocale: () => 'tr' }))

import { setupInertiaInterceptors } from '@/setup/inertia-interceptors'

describe('inertia navigate interceptor', () => {
  const reload = vi.fn()
  const navigate = (props) => listeners.navigate({ detail: { page: { props } } })

  beforeEach(() => {
    reload.mockClear()
    vi.stubGlobal('location', { reload })
    setupInertiaInterceptors()
  })

  afterEach(() => vi.unstubAllGlobals())

  it('reloads when history restores a page in another locale', () => {
    navigate({ config: { locale: 'en' } })
    expect(reload).toHaveBeenCalledTimes(1)
  })

  it('does not reload when the locale matches', () => {
    navigate({ config: { locale: 'tr' } })
    expect(reload).not.toHaveBeenCalled()
  })

  it('does not reload when the page has no locale', () => {
    navigate({})
    expect(reload).not.toHaveBeenCalled()
  })
})
