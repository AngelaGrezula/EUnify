import { Plus } from 'lucide-react'

/**
 * THE GOLD "+" CREATE BUTTON, AND THE ROOM IT NEEDS.
 *
 * The button is fixed to the viewport's bottom-right corner, so on its own it
 * sat on top of whatever ended the page there - on the Events list, the
 * right-aligned "Previous / Next" pagination. A higher z-index would only
 * decide which of the two is hidden. Instead the page RESERVES the corner: a
 * spacer, rendered where the button is, ends the page with at least the
 * button's height plus its offset (and the device's safe-area inset), so the
 * last controls on the page always scroll clear of it.
 *
 * One component for every page that offers it (Dashboard, Events), so the
 * button and its clearance can never drift apart again.
 */
export const FAB_SIZE_REM = 3.5        // w-14 / h-14
export const FAB_OFFSET_REM = 2        // bottom-8 / right-8
export const FAB_GAP_REM = 1           // breathing room above the button
export const FAB_CLEARANCE_REM = FAB_OFFSET_REM + FAB_SIZE_REM + FAB_GAP_REM

export default function FloatingCreateButton({ onClick, title = 'Create event' }) {
  return (
    <>
      <div aria-hidden="true" data-testid="fab-clearance"
           style={{ height: `calc(${FAB_CLEARANCE_REM}rem + env(safe-area-inset-bottom, 0px))` }} />
      <button onClick={onClick} title={title} aria-label={title} data-testid="create-fab"
        className="fixed w-14 h-14 rounded-full bg-gold text-white shadow-lg hover:bg-gold-dark flex items-center justify-center"
        style={{
          bottom: `calc(${FAB_OFFSET_REM}rem + env(safe-area-inset-bottom, 0px))`,
          right:  `calc(${FAB_OFFSET_REM}rem + env(safe-area-inset-right, 0px))`,
        }}>
        <Plus size={26}/>
      </button>
    </>
  )
}
