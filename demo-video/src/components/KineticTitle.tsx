import React from 'react';
import { interpolate, useCurrentFrame } from 'remotion';
import { COLORS, FONTS, MOTION } from '../theme/tokens';

export const KineticTitle: React.FC<{
  readonly children: string;
  readonly color: string;
  readonly size: number;
  readonly delay?: number;
}> = ({ children, color, size, delay = 0 }) => {
  const frame = useCurrentFrame();
  const words = children.split(' ');
  const barProgress = interpolate(frame, [delay + 4, delay + 18], [0, 1], {
    extrapolateLeft: 'clamp',
    extrapolateRight: 'clamp',
    easing: MOTION.enter,
  });

  return (
    <div style={{ overflow: 'hidden', paddingBottom: 4 }}>
      <div style={{
        display: 'flex', flexWrap: 'wrap', columnGap: '0.26em',
        color, fontFamily: FONTS.primary, fontWeight: 700, fontSize: size, lineHeight: 1.12,
      }}>
        {words.map((word, idx) => {
          const wordStart = delay + idx * 2;
          const progress = interpolate(frame, [wordStart, wordStart + 12], [0, 1], {
            extrapolateLeft: 'clamp',
            extrapolateRight: 'clamp',
            easing: MOTION.overshoot,
          });
          return (
            <span
              key={`${word}-${idx}`}
              style={{
                display: 'inline-block',
                opacity: Math.min(1, progress * 1.15),
                translate: `0 ${(1 - progress) * 26}px`,
              }}
            >
              {word}
            </span>
          );
        })}
      </div>
      <div style={{
        marginTop: 4, width: Math.min(84, Math.max(40, size * 1.1)), height: 3, borderRadius: 2,
        background: color === COLORS.surfaceWhite ? COLORS.brandBg : COLORS.brandAccent,
        scale: `${barProgress} 1`, transformOrigin: 'left', opacity: 0.9,
      }} />
    </div>
  );
};
