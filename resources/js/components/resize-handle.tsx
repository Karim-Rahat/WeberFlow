import { useEffect, useRef, useState, type KeyboardEvent, type PointerEvent } from 'react';

/**
 * A width the user can drag between a minimum and a maximum, remembered in localStorage.
 */
export function useResizableWidth(storageKey: string, initial: number, min: number, max: number) {
    const clamp = (value: number) => Math.min(max, Math.max(min, Math.round(value)));
    const [width, setWidth] = useState(() => {
        const saved = Number(localStorage.getItem(storageKey));
        return saved ? clamp(saved) : initial;
    });

    useEffect(() => {
        localStorage.setItem(storageKey, String(width));
    }, [storageKey, width]);

    return { width, setWidth: (value: number) => setWidth(clamp(value)), reset: () => setWidth(initial), min, max };
}

/**
 * The draggable edge on the right of a resizable column. Drag it, use the arrow keys, or double-click to reset.
 */
export function ResizeHandle({ label, width, min, max, onResize, onReset, className = '' }: { label: string; width: number; min: number; max: number; onResize: (width: number) => void; onReset: () => void; className?: string }) {
    const drag = useRef<{ startX: number; startWidth: number } | null>(null);
    const [dragging, setDragging] = useState(false);

    function start(event: PointerEvent<HTMLDivElement>) {
        if (event.button !== 0) {
            return;
        }
        event.preventDefault();
        event.currentTarget.setPointerCapture(event.pointerId);
        drag.current = { startX: event.clientX, startWidth: width };
        setDragging(true);
        document.body.style.userSelect = 'none';
        document.body.style.cursor = 'col-resize';
    }

    function move(event: PointerEvent<HTMLDivElement>) {
        if (drag.current) {
            onResize(drag.current.startWidth + event.clientX - drag.current.startX);
        }
    }

    function stop() {
        drag.current = null;
        setDragging(false);
        document.body.style.userSelect = '';
        document.body.style.cursor = '';
    }

    function nudge(event: KeyboardEvent<HTMLDivElement>) {
        const step = event.shiftKey ? 48 : 16;
        if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            onResize(width + (event.key === 'ArrowRight' ? step : -step));
        }
    }

    return <div
        role="separator"
        aria-label={label}
        aria-orientation="vertical"
        aria-valuenow={width}
        aria-valuemin={min}
        aria-valuemax={max}
        tabIndex={0}
        title="Drag to resize, double-click to reset"
        onPointerDown={start}
        onPointerMove={move}
        onPointerUp={stop}
        onPointerCancel={stop}
        onDoubleClick={onReset}
        onKeyDown={nudge}
        className={`group absolute inset-y-0 z-30 w-2 -translate-x-1/2 cursor-col-resize touch-none outline-none ${className}`}
    >
        <span className={`absolute inset-y-0 left-1/2 w-0.5 -translate-x-1/2 transition-colors ${dragging ? 'bg-[#4573d2]' : 'bg-transparent group-hover:bg-[#4573d2]/70 group-focus-visible:bg-[#4573d2]'}`} />
    </div>;
}
