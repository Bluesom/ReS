const styles = document.createElement('style')
styles.textContent = `
    .page-transition-loader {
        position: fixed;
        inset: 0;
        z-index: 9999;
        display: grid;
        place-items: center;
        background: rgba(25, 51, 47, 0.96);
        color: #fff;
        opacity: 0;
        visibility: hidden;
        pointer-events: none;
        transition: opacity 180ms ease, visibility 180ms ease;
    }

    .page-transition-loader.is-visible {
        opacity: 1;
        visibility: visible;
    }

    .page-transition-loader__content {
        display: grid;
        justify-items: center;
        gap: 1rem;
        font: 500 0.9rem/1.5 Poppins, sans-serif;
        letter-spacing: 0.04em;
    }

    .page-transition-loader__spinner {
        width: 2.75rem;
        height: 2.75rem;
        border: 3px solid rgba(255, 255, 255, 0.25);
        border-top-color: #c6a76b;
        border-radius: 50%;
        animation: page-transition-spin 700ms linear infinite;
    }

    @keyframes page-transition-spin {
        to { transform: rotate(360deg); }
    }

    @media (prefers-reduced-motion: reduce) {
        .page-transition-loader {
            transition: none;
        }

        .page-transition-loader__spinner {
            animation-duration: 2s;
        }
    }
`
document.head.append(styles)

const loader = document.createElement('div')
loader.className = 'page-transition-loader'
loader.setAttribute('role', 'status')
loader.setAttribute('aria-live', 'polite')
loader.setAttribute('aria-label', 'Loading')

const content = document.createElement('div')
content.className = 'page-transition-loader__content'
const spinner = document.createElement('span')
spinner.className = 'page-transition-loader__spinner'
spinner.setAttribute('aria-hidden', 'true')
const label = document.createElement('span')
label.textContent = 'Loading…'
content.append(spinner, label)
loader.append(content)
document.body.append(loader)

const activeRequests = new Set()
let visibleAt = 0
let showTimer = null
let hideTimer = null
let navigationTimer = null
let navigationPending = false

const revealLoader = () => {
    clearTimeout(hideTimer)
    if (loader.classList.contains('is-visible')) return
    visibleAt = Date.now()
    loader.classList.add('is-visible')
    document.body.setAttribute('aria-busy', 'true')
}

const hideLoader = () => {
    clearTimeout(showTimer)
    if (navigationPending || activeRequests.size) return

    const remainingVisibleTime = Math.max(0, 240 - (Date.now() - visibleAt))
    clearTimeout(hideTimer)
    hideTimer = setTimeout(() => {
        if (navigationPending || activeRequests.size) return
        loader.classList.remove('is-visible')
        document.body.removeAttribute('aria-busy')
    }, remainingVisibleTime)
}

export const beginLoading = () => {
    const request = {}
    activeRequests.add(request)
    clearTimeout(hideTimer)
    if (activeRequests.size === 1 && !navigationPending) {
        showTimer = setTimeout(() => {
            if (activeRequests.size) revealLoader()
        }, 100)
    }

    return () => {
        activeRequests.delete(request)
        if (!activeRequests.size) hideLoader()
    }
}

export const navigateWithLoading = (url, { replace = false } = {}) => {
    const destination = new URL(url, window.location.href)
    if (destination.origin !== window.location.origin) {
        window.location.assign(destination.href)
        return
    }

    if (navigationPending) return
    navigationPending = true
    clearTimeout(showTimer)
    revealLoader()
    navigationTimer = setTimeout(() => {
        if (replace) {
            window.location.replace(destination.href)
        } else {
            window.location.assign(destination.href)
        }
    }, 140)
}

const isSamePageNavigation = (destination) =>
    destination.origin === window.location.origin &&
    destination.pathname === window.location.pathname &&
    destination.search === window.location.search

document.addEventListener('click', (event) => {
    if (event.defaultPrevented || event.button !== 0 ||
        event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return
    }

    const link = event.target instanceof Element ? event.target.closest('a[href]') : null
    if (!link || link.hasAttribute('download') ||
        (link.target && link.target !== '_self') ||
        link.relList.contains('external')) {
        return
    }

    let destination
    try {
        destination = new URL(link.href, window.location.href)
    } catch {
        return
    }

    if (destination.protocol !== 'http:' && destination.protocol !== 'https:') return
    if (isSamePageNavigation(destination)) return

    event.preventDefault()
    navigateWithLoading(destination.href)
})

window.addEventListener('pageshow', (event) => {
    if (!event.persisted) return
    clearTimeout(navigationTimer)
    navigationPending = false
    activeRequests.clear()
    loader.classList.remove('is-visible')
    document.body.removeAttribute('aria-busy')
})
