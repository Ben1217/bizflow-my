import { mountSuspended } from '@nuxt/test-utils/runtime'
import { expect, test } from 'vitest'
import DefaultLayout from '~/layouts/default.vue'

test('renders the top bar, side menu and page content', async () => {
  const layout = await mountSuspended(DefaultLayout, {
    slots: { default: () => 'Page content' },
  })

  expect(layout.get('header').text()).toBe('InvoiceDesk')
  expect(layout.get('nav').text()).toContain('System health')
  expect(layout.get('main').text()).toBe('Page content')
})
