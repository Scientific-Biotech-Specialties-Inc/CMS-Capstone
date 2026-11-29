import React from 'react';
import { Building2, FileText, ShieldCheck, FileSignature } from 'lucide-react';
import { interpolate, spring, useCurrentFrame, useVideoConfig } from 'remotion';
import { BrandLockup } from '../components/BrandLockup';
import type { SceneProps } from '../components/EditedScene';
import { KineticTitle } from '../components/KineticTitle';
import { SaaSStage } from '../components/SaaSStage';
import { SceneAudioAndCaptions } from '../components/SceneAudioAndCaptions';
import { SfxCue } from '../components/SfxCue';
import { DEMO_SCENES } from '../script/scenes';
import { COLORS, FONTS, MOTION, SHADOWS } from '../theme/tokens';

const STEPS = [
  { title: 'Vendors', icon: Building2, time: 12.8 },
  { title: 'Contracts', icon: FileText, time: 13.7 },
  { title: 'Risk Review', icon: ShieldCheck, time: 14.35 },
  { title: 'Approvals', icon: FileSignature, time: 15.1 },
];

export const Scene01Intro: React.FC<SceneProps> = ({ voiceoverFile, captions }) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const titleEnd = Math.round(5.2 * fps);
  const titleOpacity = interpolate(frame, [titleEnd - 10, titleEnd], [1, 0], {
    extrapolateLeft: 'clamp', extrapolateRight: 'clamp', easing: MOTION.exit,
  });
  const connectorDraw = interpolate(frame, [Math.round(12.8 * fps), Math.round(15.6 * fps)], [0, 1], {
    extrapolateLeft: 'clamp', extrapolateRight: 'clamp', easing: MOTION.move,
  });

  return (
    <SaaSStage variant="brand">
      <div style={{ position: 'absolute', left: 112, right: 112, top: 304, opacity: titleOpacity }}>
        <KineticTitle size={80} color={COLORS.surfaceWhite}>Built for SBSI</KineticTitle>
        <KineticTitle size={42} color={COLORS.brandBg} delay={8}>Diagnostic and industrial laboratories</KineticTitle>
      </div>
      <div style={{ position: 'absolute', left: 112, top: 248 }}>
        <BrandLockup variant="hero" delayFrames={titleEnd} />
        <SfxCue name="whoosh" fromFrame={titleEnd} volume={0.24} />
      </div>
      <svg width={1920} height={1080} style={{ position: 'absolute', inset: 0, pointerEvents: 'none' }}>
        <line
          x1={260} y1={598} x2={1660} y2={598}
          stroke="rgba(239,246,255,0.45)" strokeWidth={3}
          strokeDasharray="1400" strokeDashoffset={(1 - connectorDraw) * 1400}
        />
      </svg>
      <div style={{
        position: 'absolute', left: 112, right: 112, top: 552,
        display: 'grid', gridTemplateColumns: 'repeat(4, 1fr)', gap: 24,
      }}>
        {STEPS.map(({ title, icon: Icon, time }, idx) => {
          const start = Math.round(time * fps);
          const progress = spring({ frame: Math.max(0, frame - start), fps, config: { damping: 13, stiffness: 140, mass: 0.8 } });
          const visible = frame >= start ? 1 : 0;
          const hoverFloat = frame >= start ? Math.sin((frame - start) * 0.08 + idx) * 3 : 0;
          return (
            <React.Fragment key={title}>
              <SfxCue name="pop" fromFrame={start} volume={0.18} />
              <div style={{
                background: COLORS.surfaceWhite, borderRadius: 16, padding: 24,
                display: 'flex', alignItems: 'center', gap: 16,
                boxShadow: SHADOWS.level3, color: COLORS.brandPrimary,
                opacity: visible * Math.min(1, progress),
                translate: `0 ${(1 - progress) * 44 + hoverFloat}px`,
                scale: String(0.9 + 0.1 * progress),
                fontFamily: FONTS.primary, fontWeight: 700, fontSize: 28,
                borderTop: `4px solid ${COLORS.brandAccent}`,
              }}>
                <div style={{
                  width: 48, height: 48, borderRadius: 12, background: COLORS.brandBg,
                  display: 'flex', alignItems: 'center', justifyContent: 'center', flexShrink: 0,
                }}>
                  <Icon size={28} color={COLORS.brandPrimary} />
                </div>
                {title}
              </div>
            </React.Fragment>
          );
        })}
      </div>
      <SceneAudioAndCaptions voiceoverFile={voiceoverFile} captions={captions} fallbackText={DEMO_SCENES[0].narration} darkBackground />
    </SaaSStage>
  );
};
