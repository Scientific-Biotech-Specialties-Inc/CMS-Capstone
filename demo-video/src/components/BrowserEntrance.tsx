import React from 'react';
import { AbsoluteFill, interpolate, spring, useCurrentFrame, useVideoConfig } from 'remotion';
import { COLORS, MOTION } from '../theme/tokens';
import { SfxCue } from './SfxCue';

export const BrowserEntrance: React.FC<{ readonly children: React.ReactNode }> = ({ children }) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const impact = Math.round(fps * 0.4);
  const end = Math.round(fps * 0.78);
  const clamp = { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' } as const;
  const open = interpolate(frame, [0, impact], [0, 1], { ...clamp, easing: MOTION.enter });
  const pitch = spring({ frame, fps, config: { damping: 16, stiffness: 130, mass: 0.85 } });
  const settle = interpolate(frame, [impact, end], [0, 1], { ...clamp, easing: MOTION.move });
  const opacity = interpolate(frame, [0, Math.round(fps * 0.14)], [0, 1], clamp);
  const trail = interpolate(frame, [0, impact - 2, end], [0, 1, 0], clamp);
  const rotX = (1 - pitch) * 4.5;

  return (
    <>
      <SfxCue name="whoosh" fromFrame={Math.round(fps * 0.05)} volume={0.18} />
      <SfxCue name="pop" fromFrame={impact} volume={0.28} />
      <AbsoluteFill style={{
        opacity,
        transform: `perspective(1600px) rotateX(${rotX}deg)`,
        scale: 0.8 + 0.22 * pitch - 0.02 * settle,
        translate: `0 ${64 * (1 - open)}px`,
        transformOrigin: '50% 46%',
      }}>
        {[1, 2].map((layer) => (
          <div key={layer} style={{
            position: 'absolute', inset: '104px 208px 136px', borderRadius: 24,
            background: layer === 1 ? COLORS.brandAccent : COLORS.brandPrimary,
            opacity: trail * (layer === 1 ? 0.28 : 0.16),
            translate: `${(layer === 1 ? -1 : 1) * 14 * trail}px ${layer * 18 * (1 - settle)}px`,
            scale: 1 + layer * 0.022 * trail,
          }} />
        ))}
        {children}
      </AbsoluteFill>
    </>
  );
};
