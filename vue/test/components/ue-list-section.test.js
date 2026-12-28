import { describe, expect, test, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createVuetify } from 'vuetify'

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal()),
  useI18n: () => ({ t: (key) => `translated:${key}` })
}))

vi.mock('@/hooks', () => ({
  useFormatter: () => ({ handleFormatter: vi.fn() })
}))

import ListSection from '@/components/shared/ListSection.vue'

const emptyRow = (props = {}) => mount(ListSection, {
  props: { items: [], ...props },
  global: { plugins: [createVuetify()] }
}).find('.ue-list-section__row--empty')

describe('ListSection empty message', () => {
  test('localizes the default message', () => {
    expect(emptyRow().text()).toBe('translated:No items to display')
  })

  test('renders a custom message as given', () => {
    expect(emptyRow({ emptyMessage: 'Nothing here' }).text()).toBe('Nothing here')
  })

  test('hides the row when the message is an empty string', () => {
    expect(emptyRow({ emptyMessage: '' }).exists()).toBe(false)
  })
})
