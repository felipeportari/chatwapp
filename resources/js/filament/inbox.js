/*
 * Alpine helpers for the chat screen (Atendimento). Loaded as a panel asset.
 */
document.addEventListener('alpine:init', () => {
    const Alpine = window.Alpine

    // Sound + desktop notification when a conversation enters the user's queue.
    Alpine.data('inboxAlerts', () => ({
        permission: 'Notification' in window ? Notification.permission : 'unsupported',

        ask() {
            Notification.requestPermission().then((permission) => (this.permission = permission))
        },

        beep() {
            try {
                const AudioContext = window.AudioContext || window.webkitAudioContext
                const ctx = new AudioContext()
                const tone = (frequency, start) => {
                    const oscillator = ctx.createOscillator()
                    const gain = ctx.createGain()
                    oscillator.type = 'sine'
                    oscillator.frequency.value = frequency
                    gain.gain.setValueAtTime(0.0001, ctx.currentTime + start)
                    gain.gain.exponentialRampToValueAtTime(0.25, ctx.currentTime + start + 0.02)
                    gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + start + 0.3)
                    oscillator.connect(gain).connect(ctx.destination)
                    oscillator.start(ctx.currentTime + start)
                    oscillator.stop(ctx.currentTime + start + 0.32)
                }
                tone(880, 0)
                tone(1320, 0.18)
                setTimeout(() => ctx.close(), 800)
            } catch (e) {
                // Autoplay blocked until the user interacts with the page.
            }
        },

        notify(detail) {
            this.beep()

            if (this.permission === 'granted' && document.visibilityState !== 'visible') {
                const notification = new Notification(detail.title, {
                    body: detail.body,
                    icon: '/favicon.svg',
                    tag: 'chatwapp-queue',
                })
                notification.onclick = () => window.focus()
            }
        },
    }))

    // Keeps the thread scrolled to the newest message and loads history on top.
    Alpine.data('inboxThread', () => ({
        nearBottom: true,
        ready: false,
        loading: false,

        init() {
            this.$nextTick(() => {
                this.toBottom(true)
                setTimeout(() => (this.ready = true), 300)
            })
        },

        onScroll() {
            const el = this.$refs.scroller
            this.nearBottom = el.scrollHeight - el.scrollTop - el.clientHeight < 160
        },

        toBottom(force = false) {
            const el = this.$refs.scroller
            if (el && (force || this.nearBottom)) {
                el.scrollTop = el.scrollHeight
            }
        },

        async older() {
            if (! this.ready || this.loading) {
                return
            }
            this.loading = true
            const el = this.$refs.scroller
            const before = el.scrollHeight
            const top = el.scrollTop
            await this.$wire.loadOlder()
            this.$nextTick(() => {
                el.scrollTop = el.scrollHeight - before + top
                this.loading = false
            })
        },
    }))

    // Composer: emoji insertion at the cursor, auto-growing textarea.
    Alpine.data('inboxComposer', () => ({
        emojis: [
            '😀', '😄', '😁', '😂', '🤣', '😊', '😇', '🙂', '😉', '😍', '🥰', '😘', '😋', '😎', '🤩', '🤔',
            '🤗', '😅', '😢', '😭', '😡', '😱', '🥲', '😴', '👍', '👎', '👏', '🙏', '💪', '👋', '👌', '✌️',
            '🤝', '🤞', '👀', '🎉', '✨', '🔥', '💯', '✅', '❌', '⚠️', '❗', '❓', '📌', '📎', '📞', '📱',
            '💬', '📷', '📄', '📍', '🕐', '⏳', '🚚', '📦', '💰', '💳', '🏠', '❤️', '💚', '💙', '💛', '🧡',
        ],

        insert(emoji) {
            const input = this.$refs.input
            const start = input.selectionStart ?? input.value.length
            const end = input.selectionEnd ?? start
            input.value = input.value.slice(0, start) + emoji + input.value.slice(end)
            input.dispatchEvent(new Event('input', { bubbles: true }))
            input.focus()
            input.selectionStart = input.selectionEnd = start + emoji.length
        },

        grow() {
            const input = this.$refs.input
            input.style.height = 'auto'
            input.style.height = Math.min(input.scrollHeight, 160) + 'px'
        },

        submit() {
            this.$wire.send().then(() => this.$nextTick(() => this.grow()))
        },
    }))
})
