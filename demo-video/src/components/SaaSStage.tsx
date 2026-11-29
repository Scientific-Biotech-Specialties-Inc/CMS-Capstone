import React from 'react';
import { AbsoluteFill, interpolate, useCurrentFrame, useVideoConfig } from 'remotion';
import { COLORS, FONTS, MOTION } from '../theme/tokens';

type SaaSStageProps = {
  readonly variant?: 'light' | 'brand';
  readonly children: React.ReactNode;
};

export const SaaSStage: React.FC<SaaSStageProps> = ({ variant = 'light', children }) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const drift = interpolate(frame, [0, 24 * fps], [-48, 64], { extrapolateRight: 'clamp' });
  const driftY = interpolate(frame, [0, 24 * fps], [28, -36], { extrapolateRight: 'clamp' });
  const gridShift = interpolate(frame, [0, 30 * fps], [0, 36], { extrapolateRight: 'extend' });
  const barReveal = interpolate(frame, [0, Math.round(fps * 0.65)], [0, 1], {
    extrapolateLeft: 'clamp', extrapolateRight: 'clamp', easing: MOTION.enter,
  });
  const brand = variant === 'brand';

  return (
    <AbsoluteFill style={{
      background: brand
        ? `linear-gradient(135deg, ${COLORS.brandPrimary}, ${COLORS.brandAccent})`
        : COLORS.pageBg,
      fontFamily: FONTS.primary,
      overflow: 'hidden',
    }}>
      <div style={{
        position: 'absolute', inset: -36,
        backgroundImage: brand
          ? 'radial-gradient(rgba(255,255,255,0.12) 1.25px, transparent 1.25px)'
          : `radial-gradient(${COLORS.brandPrimary}16 1.25px, transparent 1.25px)`,
        backgroundSize: '36px 36px',
        translate: `${gridShift % 36}px ${-(gridShift % 36)}px`,
        pointerEvents: 'none',
      }} />
      <div style={{
        position: 'absolute', top: -280, right: -176, width: 980, height: 980,
        borderRadius: '50%', translate: `${drift}px ${driftY * 0.5}px`,
        background: `radial-gradient(circle, rgba(46,133,216,${brand ? 0.38 : 0.13}), transparent 72%)`,
        pointerEvents: 'none',
      }} />
      <div style={{
        position: 'absolute', bottom: -340, left: -220, width: 880, height: 880,
        borderRadius: '50%', translate: `${-drift * 0.7}px ${-driftY}px`,
        background: `radial-gradient(circle, rgba(37,37,120,${brand ? 0.34 : 0.08}), transparent 72%)`,
        pointerEvents: 'none',
      }} />
      {!brand && (
        <div style={{
          position: 'absolute', top: 0, left: 0, right: 0, height: 4,
          background: `linear-gradient(90deg, ${COLORS.brandPrimary}, ${COLORS.brandAccent})`,
          scale: `${barReveal} 1`, transformOrigin: 'left',
          pointerEvents: 'none',
        }} />
      )}
      {children}
    </AbsoluteFill>
  );
};
