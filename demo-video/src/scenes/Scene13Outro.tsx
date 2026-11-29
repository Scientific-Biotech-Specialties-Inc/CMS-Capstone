import React from 'react';
import { CheckCircle2 } from 'lucide-react';
import { interpolate, spring, useCurrentFrame, useVideoConfig } from 'remotion';
import { BrandLockup } from '../components/BrandLockup';
import type { SceneProps } from '../components/EditedScene';
import { KineticTitle } from '../components/KineticTitle';
import { SaaSStage } from '../components/SaaSStage';
import { SceneAudioAndCaptions } from '../components/SceneAudioAndCaptions';
import { SfxCue } from '../components/SfxCue';
import { DEMO_SCENES } from '../script/scenes';
import { COLORS, FONTS, MOTION, SHADOWS } from '../theme/tokens';

export const Scene13Outro: React.FC<SceneProps> = ({ voiceoverFile, captions }) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const resolveAt = Math.round(4.1 * fps);
  const opacity = interpolate(frame, [resolveAt - 12, resolveAt], [1, 0], {
    extrapolateLeft: 'clamp', extrapolateRight: 'clamp', easing: MOTION.exit,
  });
  const pillProgress = spring({
    frame: Math.max(0, frame - (resolveAt + 12)),
    fps,
    config: { damping: 14, stiffness: 130, mass: 0.85 },
  });
  const ringScale = frame >= resolveAt ? 0.96 + Math.sin((frame - resolveAt) * 0.08) * 0.03 : 0.8;

  return (
    <SaaSStage variant="brand">
      <div style={{ position: 'absolute', left: 112, top: 288, opacity }}>
        <KineticTitle size={76} color={COLORS.surfaceWhite}>Every vendor. Every clause.</KineticTitle>
        <KineticTitle size={76} color={COLORS.brandBg} delay={Math.round(fps * 1.65)}>
          Every approval and signature.
        </KineticTitle>
      </div>
      <div style={{
        position: 'absolute', inset: '0 112px 96px',
        display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center', gap: 36,
      }}>
        <div style={{ position: 'relative', display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
          {frame >= resolveAt && (
            <div style={{
              position: 'absolute', width: 920, height: 240, borderRadius: 999,
              border: '2px solid rgba(255,255,255,0.18)',
              scale: String(ringScale), opacity: pillProgress * 0.65, pointerEvents: 'none',
            }} />
          )}
          <BrandLockup variant="hero" delayFrames={resolveAt} />
        </div>
        {frame >= resolveAt + 12 && (
          <div style={{
            display: 'inline-flex', alignItems: 'center', gap: 12,
            padding: '14px 32px', borderRadius: 999,
            backgroundColor: COLORS.surfaceWhite, boxShadow: SHADOWS.level4,
            opacity: Math.min(1, pillProgress),
            scale: String(0.88 + 0.12 * pillProgress),
            translate: `0 ${(1 - pillProgress) * 18}px`,
          }}>
            <CheckCircle2 size={24} color={COLORS.success} />
            <span style={{ fontFamily: FONTS.primary, fontSize: 22, fontWeight: 700, color: COLORS.brandPrimary }}>
              SBSI Contract Management System (CMS)
            </span>
          </div>
        )}
      </div>
      <SfxCue name="whoosh" fromFrame={resolveAt} volume={0.24} />
      <SfxCue name="pop" fromFrame={resolveAt + 12} volume={0.22} />
      <SceneAudioAndCaptions voiceoverFile={voiceoverFile} captions={captions} fallbackText={DEMO_SCENES[12].narration} darkBackground />
    </SaaSStage>
  );
};
