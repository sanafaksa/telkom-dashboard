import { useRef } from 'react';
import { createPortal } from 'react-dom';
import { AnimatePresence, MotionConfig, motion } from 'framer-motion';

/*
 * Cangkang modal bersama: overlay fade in/out + kotak modal scale & slide saat masuk,
 * scale-down & fade-out saat keluar (sebelum unmount). Animasinya SELALU aktif:
 * reducedMotion="never" mengabaikan preferensi "kurangi animasi" dari OS/browser.
 *
 * Pemakaian: rendered selalu (bukan `cond && <Modal/>`), dengan `open` sebagai pengendali.
 * Jika isi modal butuh data yang sudah dikosongkan saat tutup, pakai useHeldValue.
 */

const BOX_EASE = [0.16, 1, 0.3, 1];

export function ModalShell({
  open,
  onClose,
  onExitComplete,
  zIndex = 'z-[100]',
  overlayClassName = 'bg-slate-900/60 backdrop-blur-sm',
  boxClassName = 'bg-white rounded-2xl shadow-xl',
  children,
}) {
  return createPortal(
    <MotionConfig reducedMotion="never">
      <AnimatePresence onExitComplete={onExitComplete}>
        {open && (
          <motion.div
            key="modal-overlay"
            className={`fixed inset-0 flex items-center justify-center p-4 ${zIndex} ${overlayClassName}`}
            initial={{ opacity: 0 }}
            animate={{ opacity: 1, transition: { duration: 0.2, ease: 'easeOut' } }}
            exit={{ opacity: 0, transition: { duration: 0.18, ease: 'easeIn' } }}
            onClick={(e) => {
              if (e.target === e.currentTarget) onClose?.();
            }}
          >
            <motion.div
              className={boxClassName}
              initial={{ opacity: 0, scale: 0.95, y: 10 }}
              animate={{ opacity: 1, scale: 1, y: 0, transition: { duration: 0.25, ease: BOX_EASE } }}
              exit={{ opacity: 0, scale: 0.95, y: 10, transition: { duration: 0.18, ease: 'easeIn' } }}
            >
              {children}
            </motion.div>
          </motion.div>
        )}
      </AnimatePresence>
    </MotionConfig>,
    document.body
  );
}

/** Menyimpan nilai terakhir yang tidak kosong, supaya isi modal tetap ada selama animasi keluar. */
export function useHeldValue(value) {
  const ref = useRef(value);
  if (value) ref.current = value;
  return value || ref.current;
}
