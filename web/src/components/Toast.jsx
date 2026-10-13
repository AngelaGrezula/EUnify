import { createContext, useContext, useState, useCallback } from 'react'
import { CheckCircle2, AlertCircle, X } from 'lucide-react'

/**
 * Success / error feedback after a mutation.
 *
 * One small provider reusing the existing palette — not a second notification
 * framework. The bell and its unread count remain untouched; this is transient
 * confirmation that an action actually took effect.
 */
const ToastContext = createContext({ success: () => {}, error: () => {} })

export function ToastProvider({ children }) {
  const [items, setItems] = useState([])

  const push = useCallback((type, message) => {
    const id = Date.now() + Math.random()
    setItems((x) => [...x, { id, type, message }])
    setTimeout(() => setItems((x) => x.filter((t) => t.id !== id)), 4000)
  }, [])

  const success = useCallback((m) => push('success', m), [push])
  const error   = useCallback((m) => push('error', m), [push])

  return (
    <ToastContext.Provider value={{ success, error }}>
      {children}
      {/* Verification is shown CENTRALLY, not as a corner chip that is easy to
          miss. It sits at the top-centre of the viewport, above page content,
          and is wide enough to read at a glance. */}
      <div className="fixed top-6 inset-x-0 z-[60] flex flex-col items-center gap-2 pointer-events-none">
        {items.map((t) => (
          <div key={t.id}
               className={`pointer-events-auto flex items-start gap-3 px-5 py-4 rounded-xl shadow-2xl border-2 text-sm w-[min(92vw,30rem)] ${
                 t.type === 'success'
                   ? 'bg-green-50 border-green-400 text-green-900'
                   : 'bg-red-50 border-red-400 text-red-900'}`}>
            {t.type === 'success'
              ? <CheckCircle2 size={22} className="mt-0.5 shrink-0"/>
              : <AlertCircle size={22} className="mt-0.5 shrink-0"/>}
            <span className="flex-1 font-medium leading-snug">{t.message}</span>
            <button onClick={() => setItems((x) => x.filter((i) => i.id !== t.id))}
                    className="opacity-50 hover:opacity-100 shrink-0"><X size={16}/></button>
          </div>
        ))}
      </div>
    </ToastContext.Provider>
  )
}

export const useToast = () => useContext(ToastContext)
