import { beginLoading, navigateWithLoading } from './navigation.js'

export const API_BASE_URL = (import.meta.env.VITE_API_BASE_URL || 'http://localhost:8000/api')
    .replace(/\/+$/, '')

const isPublicAuthEndpoint = (url) => {
    const pathname = new URL(url, window.location.origin).pathname
    return /\/auth\/(?:login|register|reset-password)$/.test(pathname) || pathname.endsWith('/login')
}

const clearSession = () => {
    sessionStorage.removeItem('adminToken')
    sessionStorage.removeItem('guestToken')
    sessionStorage.removeItem('guestName')
    sessionStorage.removeItem('guestEmail')
}

export const apiFetch = async (url, options = {}) => {
    const headers = new Headers(options.headers || {})
    headers.set('Accept', 'application/json')
    headers.set('X-Requested-With', 'XMLHttpRequest')

    const authEndpoint = isPublicAuthEndpoint(url)
    const token = authEndpoint
        ? null
        : sessionStorage.getItem('adminToken') || sessionStorage.getItem('guestToken')
    if (token && !headers.has('Authorization')) {
        headers.set('Authorization', `Bearer ${token}`)
    }

    const finishLoading = beginLoading()
    try {
        const response = await fetch(url, { ...options, headers })
        if (response.status === 401 && headers.has('Authorization') && !authEndpoint) {
            clearSession()
            if (window.location.pathname !== '/login') {
                navigateWithLoading('/login#login', { replace: true })
            }
        }

        return response
    } finally {
        finishLoading()
    }
}
