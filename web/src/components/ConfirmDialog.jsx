import { createContext, useContext, useState, useCallback, useRef, useEffect } from 'react'
import { AlertTriangle } from 'lucide-react'

/**
 * Centred confirmation for consequential actions.
 *
 * A modal in the middle of the screen, not an inline strip that can be missed.
 * Usage:
 *
 *   const ok = await confirm({ title, message, confirmLabel, cancelLabel, destructive })
 *   if (!ok) return                      // dismissed: no request is ever sent
 *
 * The promise resolves false on dismissal, so the caller cannot accidentally
 * fire a mutation. `busy` blocks a second confirm while one is in flight.
 *
 * ONE DIALOG, EVER. The open dialog is a SINGLE piece of state on this
 * provider, so two confirmations cannot be on screen at the same time however
 * many places ask for one. Publish, Delete and Cancel Event used to render
 * their own inline panels from their own independent booleans, which could
 * stack three deep down the page.
 *
 * LATEST ACTION WINS. Asking for a confirmation while one is already open
 * resolves the previous one FALSE first - so the superseded caller does
 * nothing at all - and then shows the new one in its place. Without that the
 * earlier promise would simply never settle and its `await` would hang for the
 * life of the page.
 */
const ConfirmContext = createContext(async () => false)

export function ConfirmProvider({ children }) {
  const [state, setState] = useState(null)
  const [busy, setBusy] = useState(false)
  const resolver = useRef(null)

  const confirm = useCallback((opts) => new Promise((resolve) => {
    // Supersede whatever was open: answer it "no", then take its place.
    resolver.current?.(false)
    resolver.current = resolve
    setBusy(false)
    setState({ confirmLabel: 'Confirm', cancelLabel: 'Cancel', destructive: false, ...opts })
  }), [])

  const finish = (answer) => {
    resolver.current?.(answer)
    resolver.current = null
    setState(null)
    setBusy(false)
  }

  // Escape dismisses, which counts as "no".
  useEffect(() => {
    if (!state) return undefined
    const onKey = (e) => { if (e.key === 'Escape' && !busy) finish(false) }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [state, busy])

  return (
    <ConfirmContext.Provider value={confirm}>
      {children}

      {state && (
        <div className="fixed inset-0 z-[70] bg-black/50 flex items-center justify-center p-4"
             data-testid="confirm-dialog">
          <div className="eu-card w-full max-w-md p-6 shadow-2xl"
               role="dialog" aria-modal="true" aria-label={state.title}>
            <div className="flex items-start gap-3 mb-3">
              <span className={`p-2 rounded-full shrink-0 ${
                state.destructive ? 'bg-red-100 text-red-600' : 'bg-amber-100 text-amber-700'}`}>
                <AlertTriangle size={20}/>
              </span>
              <div>
                <h3 className="font-semibold text-lg leading-tight">{state.title}</h3>
                {state.message && (
                  <p className="text-sm text-gray-600 mt-1.5">{state.message}</p>
                )}
              </div>
            </div>

            <div className="flex justify-end gap-2 mt-6">
              <button className="eu-btn-ghost" disabled={busy}
                      onClick={() => finish(false)}>{state.cancelLabel}</button>
              <button autoFocus disabled={busy}
                      className={`eu-btn text-white ${
                        state.destructive
                          ? 'bg-red-600 hover:bg-red-700'
                          : 'bg-maroon hover:bg-maroon-light'}`}
                      onClick={() => { setBusy(true); finish(true) }}>
                {state.confirmLabel}
              </button>
            </div>
          </div>
        </div>
      )}
    </ConfirmContext.Provider>
  )
}

export const useConfirm = () => useContext(ConfirmContext)
