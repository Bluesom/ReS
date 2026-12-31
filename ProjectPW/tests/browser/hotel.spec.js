import { expect, test } from '@playwright/test'

const testPassword = 'BrowserPass1!'

const dateInDays = (days) => {
    const date = new Date()
    date.setUTCDate(date.getUTCDate() + days)
    return date.toISOString().slice(0, 10)
}

const createBookingRequest = async (page, daysAhead) => {
    await page.goto('/book')
    await expect(page.locator('#room-type')).toBeEnabled()
    await page.locator('#arrival').fill(dateInDays(daysAhead))
    await page.locator('#departure').fill(dateInDays(daysAhead + 2))
    await page.locator('#room-type').selectOption('RT-E2E')

    const submit = page.locator('#booking-request-form button[type="submit"]')
    const status = page.locator('#booking-form-status')
    await submit.click()
    await expect(status).toContainText('room(s) available')
    await submit.click()
    await expect(status).toContainText('Booking reference:')
    const match = (await status.textContent()).match(/Booking reference:\s*(B-[A-Za-z0-9-]+)/)
    expect(match).not.toBeNull()
    return match[1]
}

const login = async (page, email) => {
    await page.goto('/login')
    await page.locator('#login-email').fill(email)
    await page.locator('#login-password').fill(testPassword)
    await page.locator('#login-form button[type="submit"]').click()
}

test('guest registration, booking, cancellation, invoice, and admin payment work in a browser', async ({ page, context }) => {
    const userStamp = Date.now()
    const guestName = `Browser Guest ${userStamp}`
    const guestEmail = `browser-guest-${userStamp}@example.test`

    await page.goto('/register')
    await expect(page.locator('#register-phone-country option[value="ID"]')).toHaveCount(1)
    await page.locator('#register-name').fill(guestName)
    await page.locator('#register-email').fill(guestEmail)
    await page.locator('#register-country').fill('Indonesia')
    await page.locator('#register-phone-country').selectOption('ID')
    await page.locator('#register-phone').fill('81234567890')
    await page.locator('#register-password').fill(testPassword)
    await page.locator('#register-confirm-password').fill(testPassword)
    await page.locator('#register-form button[type="submit"]').click()
    await expect(page).toHaveURL(/\/login/)

    await login(page, guestEmail)
    await expect(page).toHaveURL('/')

    const cancellableBookingId = await createBookingRequest(page, 8)
    await page.goto('/profile')
    await page.locator('#tab-bookings').click()
    await expect(page.locator('#bookings-list')).toContainText(cancellableBookingId)

    const invoicePagePromise = context.waitForEvent('page')
    await page.locator(`.booking-invoice-btn[data-booking-id="${cancellableBookingId}"]`).click()
    const invoicePage = await invoicePagePromise
    await expect(invoicePage.getByRole('heading', { name: 'Reservation invoice / receipt' })).toBeVisible()
    await expect(invoicePage.locator('#invoice')).toContainText(cancellableBookingId)
    await invoicePage.close()

    page.on('dialog', (dialog) => dialog.accept())
    await page.locator(`.booking-cancel-btn[data-booking-id="${cancellableBookingId}"]`).click()
    await expect(page.locator('#bookings-list')).toContainText('Cancelled')

    const paymentBookingId = await createBookingRequest(page, 15)
    await login(page, 'browser-admin@example.test')
    await expect(page).toHaveURL(/\/admin/)
    await expect(page.locator('#bookings-table-body')).toContainText(guestName)
    await page.locator('.sidebar-nav-link[data-view="bookings"]').click()
    await page.locator('.status-filter-chip[data-status="pending"]').click()
    const bookingRow = page.locator('#bookings-table-body tr').filter({ hasText: guestName })
    await expect(bookingRow).toContainText('Browser Test Room')
    await bookingRow.locator('.view-booking-btn').click()
    await page.locator('#modal-payment-method').selectOption('cash')
    await page.locator('#modal-payment-record').click()
    await expect(page.locator('#modal-payment-history')).toContainText('Payment')
    await expect(page.locator('#modal-payment-status')).toContainText('Partial')

    await login(page, guestEmail)
    await expect(page).toHaveURL('/')
    await page.goto('/profile')
    await page.locator('#tab-bookings').click()
    await expect(page.locator('#bookings-list')).toContainText(paymentBookingId)
    const paidInvoicePromise = context.waitForEvent('page')
    await page.locator(`.booking-invoice-btn[data-booking-id="${paymentBookingId}"]`).click()
    const paidInvoicePage = await paidInvoicePromise
    await expect(paidInvoicePage.locator('#invoice')).toContainText(paymentBookingId)
    await expect(paidInvoicePage.locator('#invoice')).toContainText(/cash/i)
    await paidInvoicePage.close()
})

test('mobile navigation opens and the registration page has no horizontal overflow', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 })
    await page.goto('/')

    const menuToggle = page.locator('.nav_toggle')
    await expect(menuToggle).toBeVisible()
    await menuToggle.click()
    await expect(menuToggle).toHaveAttribute('aria-expanded', 'true')

    await page.goto('/register')
    const hasHorizontalOverflow = await page.evaluate(() =>
        document.documentElement.scrollWidth > window.innerWidth
    )
    expect(hasHorizontalOverflow).toBe(false)
})
