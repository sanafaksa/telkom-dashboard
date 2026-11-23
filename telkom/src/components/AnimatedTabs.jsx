import { useId, useLayoutEffect, useRef, useState } from 'react';
import { AnimatePresence, MotionConfig, motion } from 'framer-motion';

/*
 * Komponen tab bersama. Semua animasinya SELALU aktif: MotionConfig reducedMotion="never"
 * mengabaikan preferensi "kurangi animasi" dari OS/browser.
 */

const PILL_SPRING = { type: 'spring', stiffness: 420, damping: 36 };
const CONTENT_EASE = [0.2, 0.7, 0.2, 1];
// Durasi total pergantian konten: fade out (150ms) + fade in (300ms), ditambah sedikit jeda.
const SWAP_LOCK_MS = 450;

/**
 * Deretan tab dengan indikator aktif yang meluncur (sliding pill) lewat layoutId.
 * `layoutId` harus unik per kelompok tab, mis. "main-dashboard-tab" atau "segment-banner-tab".
 */
export function SlidingTabs({
  layoutId,
  items,
  value,
  onChange,
  ariaLabel,
  className = '',
  buttonClassName = '',
  activeClassName = 'text-white',
  inactiveClassName = 'text-slate-600 hover:text-slate-900 hover:bg-white/70',
  pillClassName = 'bg-[#1D4ED8] shadow-xs',
}) {
  return (
    <MotionConfig reducedMotion="never">
      <div role="tablist" aria-label={ariaLabel} className={`relative flex items-center gap-1 ${className}`}>
        {items.map((item) => {
          const isActive = item.value === value;
          return (
            <button
              key={item.value}
              type="button"
              role="tab"
              aria-selected={isActive}
              onClick={() => onChange(item.value)}
              className={`relative px-4 py-2 text-xs font-semibold rounded-lg whitespace-nowrap cursor-pointer focus:outline-none transition-colors duration-300 ${buttonClassName} ${
                isActive ? activeClassName : inactiveClassName
              }`}
            >
              {isActive && (
                <motion.span
                  layoutId={layoutId}
                  aria-hidden="true"
                  className={`absolute inset-0 rounded-lg ${pillClassName}`}
                  transition={PILL_SPRING}
                />
              )}
              <span className="relative z-10">{item.label}</span>
            </button>
          );
        })}
      </div>
    </MotionConfig>
  );
}

/**
 * Toggle metrik di header grafik (mis. "Total Order | Per Divisi | Nilai (Rp Jt)") yang dipakai
 * di dalam modal maupun kartu grafik. Setiap instance punya layoutId sendiri (useId), sehingga
 * dua grafik yang terbuka bersamaan tidak saling menarik pill aktifnya.
 */
export function ChartToggle({ items, value, onChange }) {
  const groupId = useId();
  return (
    <SlidingTabs
      layoutId={`modal-chart-tab-${groupId}`}
      ariaLabel="Pilih metrik grafik"
      items={items}
      value={value}
      onChange={onChange}
      className="bg-white p-1 rounded-xl border border-slate-200 text-xs font-semibold shadow-2xs"
      buttonClassName="px-3.5 py-1.5"
      activeClassName="text-white shadow-2xs"
      inactiveClassName="text-slate-600 hover:text-slate-900 hover:bg-slate-50"
      pillClassName="bg-[#1D4ED8]"
    />
  );
}

/**
 * Pembungkus konten tab: saat `tabKey` berganti, konten lama fade out lalu konten baru
 * fade in + geser vertikal 8px (mode="wait"). Tinggi wrapper dikunci sebentar supaya
 * layout di bawahnya tidak loncat saat konten diganti.
 */
export function TabPanel({ tabKey, children, className = '' }) {
  const boxRef = useRef(null);
  const prevKeyRef = useRef(tabKey);
  const [hold, setHold] = useState(null);

  useLayoutEffect(() => {
    if (prevKeyRef.current === tabKey) return undefined;
    prevKeyRef.current = tabKey;
    // Saat effect ini jalan, konten lama masih di DOM (mode="wait"), jadi tingginya masih yang lama.
    setHold(boxRef.current?.offsetHeight ?? null);
    const id = setTimeout(() => setHold(null), SWAP_LOCK_MS);
    return () => clearTimeout(id);
  }, [tabKey]);

  return (
    <MotionConfig reducedMotion="never">
      <div ref={boxRef} className={className} style={hold ? { minHeight: hold } : undefined}>
        <AnimatePresence mode="wait" initial={false}>
          <motion.div
            key={tabKey}
            initial={{ opacity: 0, y: 8 }}
            animate={{ opacity: 1, y: 0, transition: { duration: 0.3, ease: CONTENT_EASE } }}
            exit={{ opacity: 0, transition: { duration: 0.15, ease: 'easeIn' } }}
          >
            {children}
          </motion.div>
        </AnimatePresence>
      </div>
    </MotionConfig>
  );
}
