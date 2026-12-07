const PAUSED_FLASH_MS = 1000

const isDesktopTopbar = () => window.matchMedia('(min-width: 1024px)').matches

const measureProbeThroughput = (byteLength, startedAt, endedAt) => {
    if (!byteLength || byteLength <= 0) {
        return null
    }

    const elapsedSeconds = Math.max((endedAt - startedAt) / 1000, 0.001)

    return byteLength / elapsedSeconds
}

const formatSpeedDetail = (bytesPerSecond, messages) => {
    if (!bytesPerSecond || !Number.isFinite(bytesPerSecond)) {
        return messages.speedMeasuring
    }

    const mbps = (bytesPerSecond * 8) / 1_000_000

    if (mbps >= 1) {
        return messages.speedMbps.replace(':speed', mbps.toFixed(1))
    }

    const kbps = (bytesPerSecond * 8) / 1_000

    return messages.speedKbps.replace(':speed', Math.max(1, Math.round(kbps)).toString())
}

const formatLastTestAgo = (lastTestAt, messages) => {
    if (!lastTestAt) {
        return messages.lastTestNever
    }

    const seconds = Math.max(0, Math.floor((Date.now() - lastTestAt) / 1000))

    return messages.lastTestSecondsAgo.replace(':seconds', String(seconds))
}

const classifyConnectionQuality = (bytesPerSecond, goodMbpsThreshold) => {
    if (!bytesPerSecond || !Number.isFinite(bytesPerSecond)) {
        return 'good'
    }

    const mbps = (bytesPerSecond * 8) / 1_000_000

    return mbps >= goodMbpsThreshold ? 'good' : 'bad'
}

const createNetworkIcon = () => {
    const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg')
    icon.setAttribute('class', 'fi-pp-connectivity-status__icon')
    icon.setAttribute('viewBox', '0 0 24 24')
    icon.setAttribute('fill', 'none')
    icon.setAttribute('stroke', 'currentColor')
    icon.setAttribute('stroke-width', '1.75')
    icon.setAttribute('aria-hidden', 'true')

    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path')
    path.setAttribute('stroke-linecap', 'round')
    path.setAttribute('stroke-linejoin', 'round')
    path.setAttribute(
        'd',
        'M8.288 15.038a5.25 5.25 0 0 1 7.424 0M5.106 11.856c3.807-3.808 9.98-3.808 13.788 0M1.924 8.674c5.565-5.565 14.587-5.565 20.152 0M12.53 18.22l-.53.53-.53-.53a.75.75 0 0 1 1.06 0Z',
    )

    icon.appendChild(path)

    return icon
}

const pathMatchesSegments = (relative, segments) =>
    (segments ?? []).some((segment) => segment && relative.includes(segment))

const detectPageMode = (
    pathname,
    {
        panelPath,
        reloadOnReconnectPathSegments,
        offlineModalPathSegments,
        driverPathSegments,
        calendarPathSegments,
    },
) => {
    const normalized = pathname.replace(/^\/+/, '').replace(/\/+$/, '')
    const panel = panelPath.replace(/^\/+|\/+$/g, '')
    let relative = normalized

    if (panel && (normalized === panel || normalized.startsWith(`${panel}/`))) {
        relative = normalized === panel ? '' : normalized.slice(panel.length + 1)
    }

    if (relative === 'login' || relative.startsWith('login/')) {
        return 'login'
    }

    const hasNamedPathBehaviours =
        Array.isArray(reloadOnReconnectPathSegments) || Array.isArray(offlineModalPathSegments)

    const offlineModalSegments = hasNamedPathBehaviours
        ? offlineModalPathSegments ?? []
        : driverPathSegments ?? []
    const reloadSegments = hasNamedPathBehaviours
        ? reloadOnReconnectPathSegments ?? []
        : [...(driverPathSegments ?? []), ...(calendarPathSegments ?? [])]

    if (pathMatchesSegments(relative, offlineModalSegments)) {
        return 'offline_modal'
    }

    if (pathMatchesSegments(relative, reloadSegments)) {
        return 'reload'
    }

    if (relative.includes('/edit')) {
        return 'edit'
    }

    return 'default'
}

const createWidgetOfflinePlaceholder = (message) => {
    const wrapper = document.createElement('div')
    wrapper.className = 'fi-pp-widget-offline'
    wrapper.setAttribute('data-fi-pp-widget-offline', 'true')
    wrapper.style.cssText =
        'display:flex;align-items:center;justify-content:center;min-height:6rem;padding:1rem;text-align:center;font-family:ui-sans-serif,system-ui,sans-serif;font-size:0.875rem;line-height:1.4;color:#78350f;background:#fffbeb;border:1px dashed #fcd34d;border-radius:0.75rem;'

    wrapper.textContent = message

    return wrapper
}

const markPendingWidgetsOffline = (message) => {
    const selectors = [
        '.fi-loading-section[wire\\:name]',
        '[wire\\:name*="Widget"].fi-loading-section',
        '[wire\\:name*="DatabaseNotifications"].fi-loading-section',
    ]

    document.querySelectorAll(selectors.join(',')).forEach((element) => {
        if (element.dataset.fiPpOfflineMarked === 'true') {
            return
        }

        element.dataset.fiPpOfflineMarked = 'true'
        element.classList.remove('fi-loading-section')
        element.replaceChildren(createWidgetOfflinePlaceholder(message))
    })
}

const mountConnectivityUi = (
    messages,
    pageMode = 'default',
    goodMbpsThreshold = 1,
    speedProbeEnabled = true,
) => {
    if (!messages) {
        return null
    }

    let currentPageMode = pageMode
    let root
    let statusChip
    let statusText
    let statusTooltip
    let tooltipOpen = false
    let onlineBanner
    let updateBanner
    let offlineModal
    let onlineHideTimer
    let isOffline = false
    let isPaused = false
    let lastKnownSpeed = null
    let lastKnownQuality = 'good'
    let lastTestAt = null
    let tooltipTicker = null
    let pausedFlashTimer = null

    const usesOfflineModal = () => currentPageMode === 'offline_modal'
    const isLoginPage = () => currentPageMode === 'login'
    const shouldReloadOnReconnect = () =>
        currentPageMode === 'offline_modal' || currentPageMode === 'reload'
    const shouldShowStatusDisplay = () => !isLoginPage()
    const onlineStatusLabel = (quality) =>
        speedProbeEnabled ? qualityLabel(quality) : messages.speedOnline
    const onlineAriaLabel = (quality, bytesPerSecond = lastKnownSpeed) => {
        if (!speedProbeEnabled) {
            return messages.speedOnline
        }

        return `${qualityLabel(quality)} — ${formatSpeedDetail(bytesPerSecond, messages)}`
    }

    const findTopbarMount = () => {
        if (isDesktopTopbar()) {
            return document.getElementById('fi-pp-connectivity-status-mount-desktop')
        }

        return document.getElementById('fi-pp-connectivity-status-mount-mobile')
    }

    let resizeListenerRegistered = false

    const registerResizeListener = () => {
        if (resizeListenerRegistered) {
            return
        }

        resizeListenerRegistered = true

        window.addEventListener('resize', () => {
            if (statusChip) {
                attachStatusChip()
            }
        })
    }

    const destroyDom = () => {
        if (pausedFlashTimer) {
            window.clearTimeout(pausedFlashTimer)
            pausedFlashTimer = null
        }

        document.getElementById('fi-pp-connectivity-root')?.remove()
        document.getElementById('fi-pp-connectivity-status')?.remove()
        document.getElementById('fi-pp-offline-modal')?.remove()
        document.getElementById('fi-pp-driver-offline-modal')?.remove()
        root = undefined
        statusChip = undefined
        statusText = undefined
        statusTooltip = undefined
        onlineBanner = undefined
        updateBanner = undefined
        offlineModal = undefined
    }

    const attachStatusChip = () => {
        if (!statusChip) {
            return
        }

        const mount = findTopbarMount()

        if (mount) {
            mount.replaceChildren(statusChip)
            statusChip.style.cssText = ''

            return
        }

        if (isDesktopTopbar()) {
            statusChip.style.position = 'fixed'
            statusChip.style.top = '0.75rem'
            statusChip.style.left = '50%'
            statusChip.style.transform = 'translateX(-50%)'
            statusChip.style.zIndex = '99998'
            document.body.appendChild(statusChip)

            return
        }

        statusChip.style.position = 'fixed'
        statusChip.style.top = '0.75rem'
        statusChip.style.right = '0.75rem'
        statusChip.style.zIndex = '99998'
        document.body.appendChild(statusChip)
    }

    let tooltipListenersRegistered = false

    const registerTooltipListeners = () => {
        if (tooltipListenersRegistered) {
            return
        }

        tooltipListenersRegistered = true

        document.addEventListener('click', closeTooltip)
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                closeTooltip()
            }
        })
    }

    const setStatusChipState = (state) => {
        if (!statusChip) {
            return
        }

        statusChip.classList.remove(
            'fi-pp-connectivity-status--good',
            'fi-pp-connectivity-status--bad',
            'fi-pp-connectivity-status--offline',
            'fi-pp-connectivity-status--paused',
        )

        if (state === 'offline') {
            statusChip.classList.add('fi-pp-connectivity-status--offline')
        } else if (state === 'paused') {
            statusChip.classList.add('fi-pp-connectivity-status--paused')
        } else if (state === 'bad') {
            statusChip.classList.add('fi-pp-connectivity-status--bad')
        } else {
            statusChip.classList.add('fi-pp-connectivity-status--good')
        }
    }

    const qualityLabel = (quality) => {
        if (quality === 'bad') {
            return messages.connectionBad
        }

        return messages.connectionGood
    }

    const refreshTooltip = (bytesPerSecond = lastKnownSpeed, quality = lastKnownQuality) => {
        if (!statusTooltip) {
            return
        }

        statusTooltip.replaceChildren()

        const statusLine = document.createElement('span')
        statusLine.className = 'fi-pp-connectivity-status__tooltip-line'

        if (isOffline) {
            statusLine.textContent = messages.speedOffline
        } else if (isPaused) {
            statusLine.textContent = messages.connectionPaused
        } else {
            statusLine.textContent = onlineStatusLabel(quality)
        }

        statusTooltip.append(statusLine)

        if (!speedProbeEnabled) {
            return
        }

        const speedLine = document.createElement('span')
        speedLine.className = 'fi-pp-connectivity-status__tooltip-line fi-pp-connectivity-status__tooltip-line--muted'
        speedLine.textContent = isOffline
            ? formatSpeedDetail(null, messages)
            : formatSpeedDetail(bytesPerSecond, messages)

        const agoLine = document.createElement('span')
        agoLine.className = 'fi-pp-connectivity-status__tooltip-line fi-pp-connectivity-status__tooltip-line--muted'
        agoLine.textContent = formatLastTestAgo(lastTestAt, messages)

        statusTooltip.append(speedLine, agoLine)
    }

    const startTooltipTicker = () => {
        if (!speedProbeEnabled || tooltipTicker) {
            return
        }

        tooltipTicker = window.setInterval(() => refreshTooltip(), 1000)
    }

    const stopTooltipTicker = () => {
        if (!tooltipTicker) {
            return
        }

        window.clearInterval(tooltipTicker)
        tooltipTicker = null
    }

    const closeTooltip = () => {
        tooltipOpen = false
        stopTooltipTicker()
        statusChip?.classList.remove('fi-pp-connectivity-status--tooltip-open')
    }

    const toggleTooltip = () => {
        if (!statusChip) {
            return
        }

        tooltipOpen = !tooltipOpen
        statusChip.classList.toggle('fi-pp-connectivity-status--tooltip-open', tooltipOpen)

        if (tooltipOpen) {
            refreshTooltip()
            startTooltipTicker()
        } else {
            stopTooltipTicker()
        }
    }

    const updateStatusDisplay = ({ quality = 'good', bytesPerSecond = lastKnownSpeed } = {}) => {
        if (isOffline) {
            setStatusChipState('offline')
            updateStatusText(messages.speedOffline)
            refreshTooltip(null)

            return
        }

        if (isPaused) {
            setStatusChipState('paused')
            updateStatusText(messages.connectionPaused)
            refreshTooltip(bytesPerSecond)

            return
        }

        setStatusChipState(speedProbeEnabled ? quality : 'good')
        lastKnownQuality = quality
        updateStatusText(onlineStatusLabel(quality))
        refreshTooltip(bytesPerSecond, quality)
    }

    const updateStatusText = (text) => {
        if (statusText) {
            statusText.textContent = text
        }
    }

    const buildDom = () => {
        root = document.createElement('div')
        root.id = 'fi-pp-connectivity-root'
        root.setAttribute('aria-live', 'polite')
        root.style.cssText =
            'position:fixed;inset:0 0 auto 0;z-index:99999;display:flex;flex-direction:column;gap:0.5rem;padding:0.75rem;pointer-events:none;'
        document.body.appendChild(root)

        statusChip = document.createElement('button')
        statusChip.type = 'button'
        statusChip.id = 'fi-pp-connectivity-status'
        statusChip.className = 'fi-pp-connectivity-status fi-pp-connectivity-status--good'
        statusChip.setAttribute('aria-label', onlineAriaLabel('good'))

        statusText = document.createElement('span')
        statusText.className = 'fi-pp-connectivity-status__text'
        statusText.textContent = onlineStatusLabel('good')

        statusTooltip = document.createElement('span')
        statusTooltip.className = 'fi-pp-connectivity-status__tooltip'
        statusTooltip.setAttribute('role', 'tooltip')

        statusChip.append(createNetworkIcon(), statusText, statusTooltip)

        statusChip.addEventListener('click', (event) => {
            event.stopPropagation()
            toggleTooltip()
        })

        statusChip.addEventListener('mouseenter', () => {
            if (!isDesktopTopbar()) {
                return
            }

            refreshTooltip()
            startTooltipTicker()
        })

        statusChip.addEventListener('mouseleave', () => {
            if (!tooltipOpen) {
                stopTooltipTicker()
            }
        })

        registerTooltipListeners()
        registerResizeListener()

        attachStatusChip()

        refreshTooltip()

        const createBanner = (variant) => {
            const banner = document.createElement('div')
            banner.hidden = true
            banner.style.cssText =
                'pointer-events:auto;margin:0 auto;max-width:36rem;width:100%;border-radius:0.75rem;padding:0.75rem 1rem;box-shadow:0 10px 15px -3px rgb(0 0 0 / 0.15);display:flex;align-items:flex-start;gap:0.75rem;font-family:ui-sans-serif,system-ui,sans-serif;font-size:0.875rem;line-height:1.4;'

            const body = document.createElement('div')
            body.style.flex = '1'

            const title = document.createElement('strong')
            title.style.display = 'block'
            title.style.marginBottom = '0.25rem'

            const text = document.createElement('span')

            const action = document.createElement('button')
            action.type = 'button'
            action.hidden = true
            action.style.cssText =
                'flex-shrink:0;appearance:none;border:0;border-radius:0.5rem;padding:0.375rem 0.75rem;font:inherit;font-weight:600;cursor:pointer;background:rgba(0,0,0,0.12);color:inherit;'

            body.append(title, text)
            banner.append(body, action)
            root.appendChild(banner)

            const variants = {
                online: {
                    background: '#dcfce7',
                    color: '#14532d',
                    border: '1px solid #86efac',
                },
                update: {
                    background: '#dbeafe',
                    color: '#1e3a8a',
                    border: '1px solid #93c5fd',
                },
            }

            const applyVariant = () => {
                const palette = variants[variant]
                banner.style.background = palette.background
                banner.style.color = palette.color
                banner.style.border = palette.border
                action.style.background = 'rgba(0,0,0,0.1)'
            }

            applyVariant()

            return {
                show: ({ heading, message, buttonLabel, onAction }) => {
                    applyVariant()
                    title.textContent = heading
                    text.textContent = message

                    if (buttonLabel && onAction) {
                        action.hidden = false
                        action.textContent = buttonLabel
                        action.onclick = onAction
                    } else {
                        action.hidden = true
                        action.onclick = null
                    }

                    banner.hidden = false
                },
                hide: () => {
                    banner.hidden = true
                },
            }
        }

        onlineBanner = createBanner('online')
        updateBanner = createBanner('update')

        if (usesOfflineModal()) {
            const overlay = document.createElement('div')
            overlay.id = 'fi-pp-offline-modal'
            overlay.hidden = true
            overlay.style.cssText =
                'position:fixed;inset:0;z-index:100000;display:flex;align-items:flex-end;justify-content:center;background:rgb(0 0 0 / 0.6);padding:1rem;'

            const card = document.createElement('div')
            card.style.cssText =
                'width:100%;max-width:24rem;border-radius:1rem;background:#fff;padding:1.5rem;box-shadow:0 25px 50px -12px rgb(0 0 0 / 0.25);'

            const heading = document.createElement('h2')
            heading.textContent = messages.offlineDriverTitle
            heading.style.cssText =
                'margin:0;text-align:center;font-family:ui-sans-serif,system-ui,sans-serif;font-size:1.5rem;font-weight:900;text-transform:uppercase;letter-spacing:0.05em;color:#111827;'

            const button = document.createElement('button')
            button.type = 'button'
            button.textContent = messages.offlineDriverOk
            button.style.cssText =
                'margin-top:1.5rem;width:100%;border:0;border-radius:0.75rem;background:#d97706;padding:1rem;font-family:ui-sans-serif,system-ui,sans-serif;font-size:1.125rem;font-weight:900;text-transform:uppercase;color:#fff;cursor:pointer;'
            button.addEventListener('click', () => {
                overlay.hidden = true
            })

            card.append(heading, button)
            overlay.appendChild(card)
            document.body.appendChild(overlay)
            offlineModal = {
                show: () => {
                    overlay.hidden = false
                },
                hide: () => {
                    overlay.hidden = true
                },
            }
        }
    }

    const ensureDom = () => {
        if (!document.getElementById('fi-pp-connectivity-root')) {
            buildDom()
        } else if (statusChip && !statusChip.isConnected) {
            attachStatusChip()
        }
    }

    const hideStatusDisplay = () => {
        if (statusChip) {
            statusChip.style.display = 'none'
        }

        clearTimeout(onlineHideTimer)
        onlineBanner?.hide()
        offlineModal?.hide()
        closeTooltip()
    }

    const applyOfflineDisplay = () => {
        document.documentElement.dataset.fiPpOffline = 'true'
        clearTimeout(onlineHideTimer)
        onlineBanner?.hide()
        updateBanner?.hide()

        if (!shouldShowStatusDisplay()) {
            hideStatusDisplay()
            markPendingWidgetsOffline(messages.widgetOffline)

            return
        }

        if (usesOfflineModal()) {
            statusChip.style.display = 'none'
            offlineModal?.show()
        } else {
            statusChip.style.display = ''
            updateStatusDisplay({ quality: 'offline' })
        }

        markPendingWidgetsOffline(messages.widgetOffline)
    }

    const applyOnlineDisplay = () => {
        if (!shouldShowStatusDisplay()) {
            hideStatusDisplay()

            return
        }

        if (statusChip) {
            statusChip.style.display = ''
        }

        const quality = classifyConnectionQuality(lastKnownSpeed, goodMbpsThreshold)

        updateStatusDisplay({ quality, bytesPerSecond: lastKnownSpeed })
        statusChip?.setAttribute('aria-label', onlineAriaLabel(quality, lastKnownSpeed))
    }

    const setOffline = ({ force = false } = {}) => {
        ensureDom()

        if (isOffline && !force) {
            return
        }

        isOffline = true
        applyOfflineDisplay()
    }

    const setOnline = () => {
        ensureDom()

        const wasOffline = isOffline
        isOffline = false
        delete document.documentElement.dataset.fiPpOffline
        offlineModal?.hide()
        applyOnlineDisplay()

        if (wasOffline) {
            if (shouldReloadOnReconnect()) {
                window.location.reload()

                return
            }

            if (!shouldShowStatusDisplay()) {
                return
            }

            onlineBanner?.show({
                heading: messages.onlineTitle,
                message: messages.onlineBody,
            })

            clearTimeout(onlineHideTimer)
            onlineHideTimer = setTimeout(() => onlineBanner?.hide(), 5000)
        }
    }

    const setOptimisticOnline = () => {
        if (isOffline) {
            return
        }

        ensureDom()
        applyOnlineDisplay()
    }

    const setSpeed = (bytesPerSecond, testedAt = Date.now()) => {
        ensureDom()

        if (isOffline || !shouldShowStatusDisplay()) {
            return
        }

        isPaused = false
        lastKnownSpeed = bytesPerSecond
        lastTestAt = testedAt
        const quality = classifyConnectionQuality(bytesPerSecond, goodMbpsThreshold)
        lastKnownQuality = quality

        updateStatusDisplay({ quality, bytesPerSecond })
        statusChip?.setAttribute('aria-label', onlineAriaLabel(quality, bytesPerSecond))
    }

    const setPaused = () => {
        if (isOffline || !shouldShowStatusDisplay()) {
            return
        }

        ensureDom()
        isPaused = true
        setStatusChipState('paused')
        updateStatusText(messages.connectionPaused)
        refreshTooltip()
        statusChip?.setAttribute('aria-label', messages.connectionPaused)
    }

    const cancelPausedFlash = () => {
        if (!pausedFlashTimer) {
            return
        }

        window.clearTimeout(pausedFlashTimer)
        pausedFlashTimer = null
    }

    const clearPaused = () => {
        if (isOffline || !shouldShowStatusDisplay()) {
            return
        }

        cancelPausedFlash()
        isPaused = false
        applyOnlineDisplay()
    }

    const flashPausedThenOnline = () => {
        if (isOffline || !shouldShowStatusDisplay()) {
            return
        }

        ensureDom()
        isPaused = true
        setStatusChipState('paused')
        updateStatusText(messages.connectionPaused)
        refreshTooltip()
        statusChip?.setAttribute('aria-label', messages.connectionPaused)

        cancelPausedFlash()
        pausedFlashTimer = window.setTimeout(() => {
            pausedFlashTimer = null
            isPaused = false
            applyOnlineDisplay()
        }, PAUSED_FLASH_MS)
    }

    const recordLastTest = (testedAt) => {
        lastTestAt = testedAt
        refreshTooltip()
    }

    const setChecking = () => {
        if (isOffline) {
            return
        }

        ensureDom()
        updateStatusDisplay({ quality: 'good' })
    }

    const showUpdate = (registration) => {
        ensureDom()

        updateBanner?.show({
            heading: messages.updateTitle,
            message: messages.updateBody,
            buttonLabel: messages.reload,
            onAction: () => {
                registration.waiting?.postMessage({ type: 'SKIP_WAITING' })
                window.location.reload()
            },
        })
    }

    const setPageMode = (mode) => {
        const rootExists = document.getElementById('fi-pp-connectivity-root')

        if (mode === currentPageMode && rootExists) {
            if (shouldShowStatusDisplay()) {
                attachStatusChip()
                applyOnlineDisplay()
            } else {
                hideStatusDisplay()
            }

            return
        }

        currentPageMode = mode
        const wasOffline = isOffline
        destroyDom()
        buildDom()

        if (!shouldShowStatusDisplay()) {
            hideStatusDisplay()

            return
        }

        if (wasOffline) {
            applyOfflineDisplay()
        } else {
            applyOnlineDisplay()
        }
    }

    ensureDom()

    if (!shouldShowStatusDisplay()) {
        hideStatusDisplay()
    }

    return {
        isOffline: () => isOffline,
        isLoginPage,
        setOffline,
        setOnline,
        setOptimisticOnline,
        setSpeed,
        setPaused,
        clearPaused,
        flashPausedThenOnline,
        recordLastTest,
        setChecking,
        showUpdate,
        setPageMode,
        ensureDom,
        markPendingWidgetsOffline: () => markPendingWidgetsOffline(messages.widgetOffline),
    }
}

class ConnectivityMonitor {
    constructor({
        pingUrl,
        baseIntervalMs,
        backoffIntervalMs,
        timeoutMs,
        failuresBeforeOffline,
        ui,
    }) {
        this.pingUrl = pingUrl
        this.baseIntervalMs = baseIntervalMs
        this.backoffIntervalMs = backoffIntervalMs
        this.timeoutMs = timeoutMs
        this.failuresBeforeOffline = failuresBeforeOffline
        this.ui = ui
        this.failureCount = 0
        this.backoffStep = 0
        this.timer = null
        this.inFlight = false
        this.paused = false
        this.abortController = null
        this.currentIntervalMs = baseIntervalMs
        this.onVisibilityChange = this.onVisibilityChange.bind(this)
        document.addEventListener('visibilitychange', this.onVisibilityChange)
    }

    isEffectivelyOffline() {
        return this.ui?.isOffline() ?? false
    }

    isTabVisible() {
        return document.visibilityState === 'visible'
    }

    onVisibilityChange() {
        if (!this.isTabVisible()) {
            this.pause()

            return
        }

        this.resume()
    }

    start() {
        if (this.isTabVisible()) {
            this.paused = false
            this.probe()
        } else {
            this.pause()
        }
    }

    stop() {
        if (this.timer) {
            window.clearTimeout(this.timer)
            this.timer = null
        }

        this.abortInFlight()
    }

    abortInFlight() {
        if (this.abortController) {
            this.abortController.abort()
            this.abortController = null
        }

        this.inFlight = false
    }

    pause() {
        if (this.paused) {
            this.stop()

            return
        }

        this.paused = true
        this.stop()
    }

    resume() {
        if (!this.paused) {
            return
        }

        this.paused = false

        if (!this.isTabVisible()) {
            return
        }

        this.probe()
    }

    scheduleNext() {
        if (this.paused || !this.isTabVisible()) {
            return
        }

        if (this.timer) {
            window.clearTimeout(this.timer)
        }

        this.timer = window.setTimeout(() => this.probe(), this.currentIntervalMs)
    }

    buildPingUrl() {
        const separator = this.pingUrl.includes('?') ? '&' : '?'

        return `${this.pingUrl}${separator}_hb=${Date.now()}`
    }

    applyBackoff() {
        const stepIndex = Math.min(this.backoffStep, this.backoffIntervalMs.length - 1)
        this.currentIntervalMs = this.backoffIntervalMs[stepIndex]
        this.backoffStep = Math.min(this.backoffStep + 1, this.backoffIntervalMs.length - 1)
    }

    resetBackoff() {
        this.backoffStep = 0
        this.currentIntervalMs = this.baseIntervalMs
    }

    validateHeartbeat(response, json) {
        if (response.headers.get('X-PWA-Heartbeat') !== 'live') {
            return false
        }

        if (!json?.ok) {
            return false
        }

        const serverMs = json.ts_ms ?? json.ts * 1000
        const ageMs = Math.abs(Date.now() - serverMs)

        return ageMs <= 30_000
    }

    handleFailure() {
        this.failureCount += 1
        this.applyBackoff()

        if (this.failureCount >= this.failuresBeforeOffline || !navigator.onLine) {
            this.ui?.setOffline()
            this.ui?.markPendingWidgetsOffline()
        }

        this.scheduleNext()
    }

    handleSuccess() {
        this.failureCount = 0
        this.resetBackoff()
        this.ui?.setOnline()
        this.scheduleNext()
    }

    async probe() {
        if (this.inFlight) {
            return
        }

        if (!this.isTabVisible()) {
            this.pause()

            return
        }

        if (this.paused) {
            return
        }

        this.inFlight = true

        if (!navigator.onLine) {
            this.inFlight = false
            this.handleFailure()

            return
        }

        this.abortController = new AbortController()

        try {
            const timeout = window.setTimeout(() => this.abortController?.abort(), this.timeoutMs)

            const response = await fetch(this.buildPingUrl(), {
                method: 'GET',
                cache: 'no-store',
                credentials: 'same-origin',
                signal: this.abortController.signal,
                headers: {
                    Accept: 'application/json',
                    'Cache-Control': 'no-cache',
                    Pragma: 'no-cache',
                    'X-PWA-Heartbeat': '1',
                },
            })

            window.clearTimeout(timeout)

            if (!response.ok) {
                throw new Error(`Heartbeat failed: ${response.status}`)
            }

            const json = await response.json()

            if (!this.validateHeartbeat(response, json)) {
                throw new Error('Heartbeat response invalid or stale')
            }

            this.handleSuccess()
        } catch (error) {
            if (error?.name === 'AbortError') {
                return
            }

            this.handleFailure()
        } finally {
            this.abortController = null
            this.inFlight = false
        }
    }
}

class SpeedProbeMonitor {
    constructor({ speedProbeUrl, expectedBytes, intervalMs, timeoutMs, resumeDelayMs, ui, isOffline }) {
        this.speedProbeUrl = speedProbeUrl
        this.expectedBytes = expectedBytes
        this.intervalMs = intervalMs
        this.timeoutMs = timeoutMs
        this.resumeDelayMs = resumeDelayMs
        this.ui = ui
        this.isOffline = isOffline
        this.timer = null
        this.resumeTimer = null
        this.inFlight = false
        this.paused = false
        this.smoothedSpeed = null
        this.lastTestAt = null
        this.abortController = null
        this.onVisibilityChange = this.onVisibilityChange.bind(this)
        document.addEventListener('visibilitychange', this.onVisibilityChange)
    }

    isTabVisible() {
        return document.visibilityState === 'visible'
    }

    onVisibilityChange() {
        if (!this.isTabVisible()) {
            this.pause()

            return
        }

        this.resume({ delayed: true })
    }

    stop() {
        if (this.timer) {
            window.clearTimeout(this.timer)
            this.timer = null
        }

        if (this.resumeTimer) {
            window.clearTimeout(this.resumeTimer)
            this.resumeTimer = null
        }

        this.abortInFlight()
    }

    abortInFlight() {
        if (this.abortController) {
            this.abortController.abort()
            this.abortController = null
        }

        this.inFlight = false
    }

    pause() {
        if (this.paused) {
            return
        }

        this.paused = true
        this.ui?.setPaused()
        this.stop()
        this.abortInFlight()
    }

    resume({ delayed = false } = {}) {
        if (!this.paused) {
            return
        }

        this.paused = false

        if (this.isOffline()) {
            return
        }

        this.ui?.flashPausedThenOnline()

        if (this.resumeTimer) {
            window.clearTimeout(this.resumeTimer)
            this.resumeTimer = null
        }

        if (this.timer) {
            window.clearTimeout(this.timer)
            this.timer = null
        }

        const scheduleProbe = () => {
            if (this.paused || !this.isTabVisible() || this.isOffline()) {
                return
            }

            const elapsed = this.lastTestAt ? Date.now() - this.lastTestAt : Number.POSITIVE_INFINITY

            if (elapsed >= this.intervalMs) {
                this.probe()
            } else {
                this.timer = window.setTimeout(() => this.probe(), this.intervalMs - elapsed)
            }
        }

        if (delayed && this.resumeDelayMs > 0) {
            this.resumeTimer = window.setTimeout(() => {
                this.resumeTimer = null
                scheduleProbe()
            }, this.resumeDelayMs)

            return
        }

        scheduleProbe()
    }

    scheduleNext() {
        if (this.paused || !this.isTabVisible()) {
            return
        }

        this.stop()
        this.timer = window.setTimeout(() => this.probe(), this.intervalMs)
    }

    smoothSpeed(bytesPerSecond) {
        if (!bytesPerSecond || !Number.isFinite(bytesPerSecond)) {
            return this.smoothedSpeed
        }

        if (this.smoothedSpeed === null) {
            this.smoothedSpeed = bytesPerSecond

            return this.smoothedSpeed
        }

        this.smoothedSpeed = this.smoothedSpeed * 0.65 + bytesPerSecond * 0.35

        return this.smoothedSpeed
    }

    start() {
        if (this.isTabVisible()) {
            this.probe()
        } else {
            this.pause()
        }
    }

    async probe() {
        if (this.inFlight) {
            return
        }

        if (!this.isTabVisible()) {
            this.pause()

            return
        }

        if (this.paused || this.isOffline()) {
            this.scheduleNext()

            return
        }

        this.inFlight = true
        const startedAt = performance.now()
        this.abortController = new AbortController()

        try {
            const timeout = window.setTimeout(() => this.abortController?.abort(), this.timeoutMs)

            // Static public file. cache: 'no-store' avoids a false "instant" browser-cache
            // result; Cloudflare Cache Rule on this path should still allow edge HIT.
            // credentials: 'same-origin' = use-credentials (Basic Auth on dev; harmless on prod).
            const response = await fetch(this.speedProbeUrl, {
                method: 'GET',
                cache: 'no-store',
                credentials: 'same-origin',
                signal: this.abortController.signal,
            })

            window.clearTimeout(timeout)

            if (!response.ok) {
                throw new Error(`Speed probe failed: ${response.status}`)
            }

            const body = await response.arrayBuffer()
            const endedAt = performance.now()

            if (body.byteLength < this.expectedBytes * 0.9) {
                throw new Error('Speed probe payload too small')
            }

            const bytesPerSecond = measureProbeThroughput(body.byteLength, startedAt, endedAt)

            if (!bytesPerSecond) {
                throw new Error('Speed probe measurement invalid')
            }

            this.lastTestAt = Date.now()
            this.ui?.recordLastTest(this.lastTestAt)
            this.ui?.setSpeed(this.smoothSpeed(bytesPerSecond), this.lastTestAt)
        } catch (error) {
            if (error?.name === 'AbortError') {
                return
            }
        } finally {
            this.abortController = null
            this.inFlight = false

            if (!this.paused && this.isTabVisible()) {
                this.scheduleNext()
            }
        }
    }
}

const observeLazyWidgets = (ui) => {
    const observer = new MutationObserver(() => {
        if (ui?.isOffline()) {
            ui.markPendingWidgetsOffline()
        }
    })

    observer.observe(document.body, {
        childList: true,
        subtree: true,
    })

    return observer
}

const registerLivewireOfflineGuards = (getOfflineState) => {
    const guard = () => getOfflineState()

    document.addEventListener('livewire:init', () => {
        if (!window.Livewire) {
            return
        }

        window.Livewire.interceptRequest(({ request, onFailure }) => {
            if (!guard()) {
                return
            }

            request.cancel()
            onFailure(() => {})
        })

        window.Livewire.interceptMessage(({ cancel, onFailure }) => {
            if (!guard()) {
                return
            }

            cancel()
            onFailure(() => {})
        })
    })
}

const dispatchConnectivityEvent = (name) => {
    window.dispatchEvent(new CustomEvent(name))
}

const startConnectivityMonitors = (config) => {
    const speedProbeEnabled = config.speedProbeEnabled !== false && Boolean(config.speedProbeUrl)
    const initialPageMode = detectPageMode(window.location.pathname, config)
    const ui = mountConnectivityUi(
        config.messages,
        initialPageMode,
        config.goodMbpsThreshold ?? 1,
        speedProbeEnabled,
    )

    if (!ui) {
        return
    }

    const originalSetOffline = ui.setOffline.bind(ui)
    const originalSetOnline = ui.setOnline.bind(ui)

    ui.setOffline = (options) => {
        const wasOffline = ui.isOffline()
        originalSetOffline(options)

        if (!wasOffline) {
            dispatchConnectivityEvent('fi-pp-connectivity:offline')
        }
    }

    ui.setOnline = () => {
        const wasOffline = ui.isOffline()
        originalSetOnline()

        if (wasOffline) {
            dispatchConnectivityEvent('fi-pp-connectivity:online')
            dispatchConnectivityEvent('pwa-back-online')
        }
    }

    const monitor = new ConnectivityMonitor({
        pingUrl: config.pingUrl,
        baseIntervalMs: config.heartbeatIntervalMs,
        backoffIntervalMs: config.heartbeatBackoffMs,
        timeoutMs: config.heartbeatTimeoutMs,
        failuresBeforeOffline: config.heartbeatFailuresBeforeOffline,
        ui,
    })

    const speedMonitor = speedProbeEnabled
        ? new SpeedProbeMonitor({
              speedProbeUrl: config.speedProbeUrl,
              expectedBytes: config.speedProbeBytes,
              intervalMs: config.speedProbeIntervalMs,
              timeoutMs: config.speedProbeTimeoutMs,
              resumeDelayMs: config.speedProbeResumeDelayMs,
              ui,
              isOffline: () => monitor.isEffectivelyOffline(),
          })
        : null

    window.__fiPpConnectivityMonitor = monitor
    window.__fiPpSpeedProbeMonitor = speedMonitor

    let monitoringActive = false

    const stopStatusMonitoring = () => {
        monitoringActive = false
        monitor.pause()
        speedMonitor?.pause()
    }

    const startStatusMonitoring = () => {
        if (monitoringActive) {
            return
        }

        monitoringActive = true
        ui.setOptimisticOnline()
        monitor.resume()
        monitor.start()
        speedMonitor?.resume()
        speedMonitor?.start()
    }

    const applyPageMode = (mode) => {
        ui.setPageMode(mode)

        if (mode === 'login') {
            stopStatusMonitoring()

            return
        }

        startStatusMonitoring()

        if (monitor.isEffectivelyOffline()) {
            ui.setOffline({ force: true })
            ui.markPendingWidgetsOffline()
        } else {
            ui.setOptimisticOnline()
        }
    }

    applyPageMode(initialPageMode)
    observeLazyWidgets(ui)
    registerLivewireOfflineGuards(() => monitor.isEffectivelyOffline())

    document.addEventListener(
        'alpine:navigate',
        (event) => {
            if (!monitoringActive || !monitor.isEffectivelyOffline()) {
                return
            }

            event.preventDefault()

            const destination = event.detail?.url
            const url = typeof destination === 'string' ? destination : destination?.href

            if (url) {
                window.location.assign(url)
            }
        },
        true,
    )

    document.addEventListener('livewire:navigated', () => {
        applyPageMode(detectPageMode(window.location.pathname, config))
    })

    window.addEventListener('offline', () => {
        if (!monitoringActive) {
            return
        }

        monitor.stop()
        speedMonitor?.stop()
        ui.setOffline()
        ui.markPendingWidgetsOffline()
        monitor.failureCount = monitor.failuresBeforeOffline
        monitor.applyBackoff()

        if (document.visibilityState === 'visible' && !monitor.paused) {
            monitor.scheduleNext()
        }
    })

    window.addEventListener('online', () => {
        if (!monitoringActive || document.visibilityState !== 'visible') {
            return
        }

        monitor.resetBackoff()
        ui.setOptimisticOnline()

        if (monitor.paused) {
            monitor.resume()
        } else {
            monitor.probe()
        }

        if (speedMonitor) {
            if (speedMonitor.paused) {
                speedMonitor.resume()
            } else {
                speedMonitor.probe()
            }
        }
    })
}

const initFiPpConnectivity = () => {
    const config = window.__fiPpConnectivity

    if (!config?.pingUrl || !config?.messages) {
        return
    }

    const start = () => startConnectivityMonitors(config)

    if (document.readyState === 'complete') {
        start()
    } else {
        window.addEventListener('load', start)
    }
}

initFiPpConnectivity()

