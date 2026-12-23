import { createContext, useCallback, useContext, useMemo, useRef, useState } from 'react'
import { AlertCircle, AlertTriangle, CheckCircle2, Info, X } from 'lucide-react'

const ToastContext = createContext(null)

const STYLES = {
  success: {
    icon: CheckCircle2,
    wrap: 'border-status-success-border bg-surface text-ink',
    accent: 'bg-status-success',
    iconClass: 'text-status-success',
  },
  error: {
    icon: AlertCircle,
    wrap: 'border-status-danger-border bg-surface text-ink',
    accent: 'bg-status-danger',
    iconClass: 'text-status-danger',
  },
  warning: {
    icon: AlertTriangle,
    wrap: 'border-status-warning-border bg-surface text-ink',
    accent: 'bg-status-warning',
    iconClass: 'text-status-warning',
  },
  info: {
    icon: Info,
    wrap: 'border-status-info-border bg-surface text-ink',
    accent: 'bg-status-info',
    iconClass: 'text-status-info',
  },
}

function ToastItem({ toast, onClose }) {
  const style = STYLES[toast.type] || STYLES.info
  const Icon = style.icon
  return (
    <div
      role={toast.type === 'error' ? 'alert' : 'status'}
      className={`pointer-events-auto flex w-[min(24rem,calc(100vw-2rem))] overflow-hidden rounded-lg border shadow-dropdown animate-fadeIn ${style.wrap}`}
    >
      <div className={`w-1 shrink-0 ${style.accent}`} aria-hidden="true" />
      <div className="flex min-w-0 flex-1 items-start gap-2.5 px-3 py-2.5">
        <Icon size={16} className={`mt-0.5 shrink-0 ${style.iconClass}`} />
        <p className="min-w-0 flex-1 text-xs leading-5 text-ink">{toast.message}</p>
        <button
          type="button"
          onClick={() => onClose(toast.id)}
          className="shrink-0 rounded p-0.5 text-muted hover:bg-bg hover:text-ink transition-colors"
          aria-label="Dismiss notification"
        >
          <X size={14} />
        </button>
      </div>
    </div>
  )
}

export function ToastProvider({ children }) {
  const [toasts, setToasts] = useState([])
  const timers = useRef(new Map())

  const remove = useCallback((id) => {
    const t = timers.current.get(id)
    if (t) { clearTimeout(t); timers.current.delete(id) }
    setToasts((prev) => prev.filter((x) => x.id !== id))
  }, [])

  const push = useCallback((type, message, opts = {}) => {
    if (!message) return
    const id = `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
    const duration = opts.duration ?? (type === 'error' ? 7000 : 4000)
    setToasts((prev) => [...prev, { id, type, message }])
    if (duration > 0) {
      timers.current.set(id, setTimeout(() => remove(id), duration))
    }
    return id
  }, [remove])

  const api = useMemo(() => ({
    success: (msg, opts) => push('success', msg, opts),
    error: (msg, opts) => push('error', msg, opts),
    warning: (msg, opts) => push('warning', msg, opts),
    info: (msg, opts) => push('info', msg, opts),
    dismiss: remove,
  }), [push, remove])

  return (
    <ToastContext.Provider value={api}>
      {children}
      <div className="pointer-events-none fixed right-4 top-4 z-[80] flex flex-col gap-2">
        {toasts.map((toast) => (
          <ToastItem key={toast.id} toast={toast} onClose={remove} />
        ))}
      </div>
    </ToastContext.Provider>
  )
}

export function useToast() {
  const ctx = useContext(ToastContext)
  if (!ctx) throw new Error('useToast must be used within ToastProvider')
  return ctx
}
