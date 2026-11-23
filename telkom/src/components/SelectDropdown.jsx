import { useEffect, useRef, useState } from 'react';
import { Check, ChevronDown } from 'lucide-react';

const CLOSE_MS = 150;
const MENU_ITEM_H = 36; // perkiraan tinggi satu opsi, dipakai untuk memutuskan arah menu
const MENU_PAD = 12;

/**
 * Dropdown custom pengganti <select> native.
 * options: array angka/string, atau { value, label }.
 * Animasi masuk & keluar (fade + scale) memakai keyframes di index.css.
 * Menu otomatis terbuka ke atas (origin-bottom) bila ruang di bawah tidak cukup.
 */
export default function SelectDropdown({
  value,
  options = [],
  onChange,
  ariaLabel,
  className = '',
  triggerClassName = '',
  menuAlign = 'left',
  suffix = null,
}) {
  const items = options.map((o) => (typeof o === 'object' ? o : { value: o, label: String(o) }));
  const current = items.find((o) => o.value === value);

  const [mounted, setMounted] = useState(false); // menu ada di DOM (termasuk saat animasi keluar)
  const [closing, setClosing] = useState(false);
  const [placement, setPlacement] = useState('down');
  const rootRef = useRef(null);
  const triggerRef = useRef(null);

  const open = mounted && !closing;

  const openMenu = () => {
    const rect = triggerRef.current?.getBoundingClientRect();
    if (rect) {
      const need = items.length * MENU_ITEM_H + MENU_PAD;
      const spaceBelow = window.innerHeight - rect.bottom;
      const spaceAbove = rect.top;
      setPlacement(spaceBelow < need && spaceAbove > spaceBelow ? 'up' : 'down');
    }
    setClosing(false);
    setMounted(true);
  };

  const closeMenu = () => {
    if (mounted && !closing) setClosing(true);
  };

  const toggle = () => (open ? closeMenu() : openMenu());

  // Setelah animasi keluar selesai, lepas menu dari DOM.
  useEffect(() => {
    if (!closing) return undefined;
    const id = setTimeout(() => {
      setMounted(false);
      setClosing(false);
    }, CLOSE_MS);
    return () => clearTimeout(id);
  }, [closing]);

  // Klik di luar & tombol Escape menutup menu.
  useEffect(() => {
    if (!open) return undefined;
    const onDown = (e) => {
      if (rootRef.current && !rootRef.current.contains(e.target)) closeMenu();
    };
    const onKey = (e) => {
      if (e.key === 'Escape') {
        closeMenu();
        triggerRef.current?.focus();
      }
    };
    document.addEventListener('mousedown', onDown);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onDown);
      document.removeEventListener('keydown', onKey);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);

  const pick = (v) => {
    onChange?.(v);
    closeMenu();
  };

  const isUp = placement === 'up';
  const alignCls = menuAlign === 'right' ? 'right-0' : 'left-0';
  const verticalCls = isUp ? 'bottom-full mb-1.5 origin-bottom' : 'top-full mt-1.5 origin-top';

  return (
    <div ref={rootRef} className={`relative inline-block ${className}`}>
      <button
        ref={triggerRef}
        type="button"
        aria-label={ariaLabel}
        aria-haspopup="listbox"
        aria-expanded={open}
        onClick={toggle}
        className={`inline-flex items-center justify-between gap-2 bg-white border border-slate-200/90 rounded-xl px-3 py-1.5 text-xs font-semibold text-slate-700 shadow-2xs hover:border-slate-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500/30 transition-colors cursor-pointer ${triggerClassName}`}
      >
        <span>{current?.label ?? value}</span>
        <ChevronDown
          size={14}
          className={`text-slate-400 shrink-0 transition-transform duration-150 ${open ? 'rotate-180' : ''}`}
        />
      </button>
      {suffix}

      {mounted && (
        <ul
          role="listbox"
          aria-label={ariaLabel}
          style={{ '--dd-y': isUp ? '4px' : '-4px' }}
          className={`absolute ${alignCls} ${verticalCls} z-50 min-w-full p-1 rounded-xl bg-white border border-slate-200/80 ring-1 ring-black/5 shadow-xl shadow-slate-900/5 ${
            closing ? 'select-dd-out' : 'select-dd-in'
          }`}
        >
          {items.map((opt) => {
            const selected = opt.value === value;
            return (
              <li key={String(opt.value)} role="option" aria-selected={selected}>
                <button
                  type="button"
                  onClick={() => pick(opt.value)}
                  className={`w-full flex items-center justify-between gap-6 px-3 py-2 rounded-lg text-xs text-left whitespace-nowrap transition-colors cursor-pointer ${
                    selected
                      ? 'bg-blue-50 text-blue-600 font-bold'
                      : 'text-slate-700 font-medium hover:bg-blue-50 hover:text-blue-600'
                  }`}
                >
                  <span>{opt.label}</span>
                  {selected && <Check size={13} strokeWidth={3} className="shrink-0" />}
                </button>
              </li>
            );
          })}
        </ul>
      )}
    </div>
  );
}
