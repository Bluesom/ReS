export const DEFAULT_CURRENCY = document.documentElement.dataset.currency || 'IDR'

export const formatCurrency = (amount, currency = DEFAULT_CURRENCY) =>
    new Intl.NumberFormat(undefined, {
        style: 'currency',
        currency,
        maximumFractionDigits: currency === 'IDR' ? 0 : 2,
    }).format(Number.isFinite(Number(amount)) ? Number(amount) : 0)
