import React from 'react';
import { Activity, Building, Ticket } from 'lucide-react';
import { interpolate, spring, useCurrentFrame, useVideoConfig } from 'remotion';
import type { SceneProps } from '../components/EditedScene';
import { KineticTitle } from '../components/KineticTitle';
import { SaaSStage } from '../components/SaaSStage';
import { SceneAudioAndCaptions } from '../components/SceneAudioAndCaptions';
import { SfxCue } from '../components/SfxCue';
import { DEMO_SCENES } from '../script/scenes';
import { COLORS, FONTS, MOTION, SHADOWS } from '../theme/tokens';

const CONNECTIONS = [
  { name: 'SERMS', detail: 'Burn rate and vendor records', icon: Activity, at: 3.6 },
  { name: 'PRS', detail: 'Products, institutions, and closing outcomes', icon: Building, at: 6.7 },
  { name: 'Ticketing System (TS)', detail: 'Contracted equipment and customer records', icon: Ticket, at: 10.7 },
];

export const Scene12Ecosystem: React.FC<SceneProps> = ({ voiceoverFile, captions }) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const hubSpring = spring({ frame, fps, config: { damping: 14, stiffness: 120, mass: 0.9 } });
  const pulseCycle = (frame % Math.round(1.4 * fps)) / Math.round(1.4 * fps);

  return (
    <SaaSStage variant="brand">
      <div style={{ position: 'absolute', left: 112, top: 80 }}>
        <KineticTitle size={56} color={COLORS.surfaceWhite}>Connected across SBSI</KineticTitle>
      </div>
      <div style={{
        position: 'absolute', left: 112, top: 460, width: 544, padding: 32,
        background: COLORS.surfaceWhite, borderRadius: 16, boxShadow: SHADOWS.level4,
        font: `700 36px ${FONTS.primary}`, color: COLORS.brandPrimary,
        scale: String(0.88 + 0.12 * hubSpring), opacity: hubSpring,
        borderLeft: `6px solid ${COLORS.brandAccent}`,
      }}>
        Contract Management
      </div>
      {CONNECTIONS.map(({ name, detail, icon: Icon, at }, index) => {
        const start = Math.round(at * fps);
        const progress = interpolate(frame, [start, start + 18], [0, 1], {
          extrapolateLeft: 'clamp', extrapolateRight: 'clamp', easing: MOTION.overshoot,
        });
        const cardBob = Math.sin((frame - start) * 0.06 + index * 1.4) * 3;
        const y = 288 + index * 176;
        const midY = y + 56;
        // Traveling data packet along orthogonally routed path M720 518 H824 V{midY} H992
        const seg = pulseCycle * 3;
        const px = seg < 1 ? 720 + seg * 104 : seg < 2 ? 824 : 824 + (seg - 2) * 168;
        const py = seg < 1 ? 518 : seg < 2 ? 518 + (seg - 1) * (midY - 518) : midY;
        const packetVisible = progress > 0.85 ? 1 : 0;

        return (
          <React.Fragment key={name}>
            <SfxCue name="pop" fromFrame={start + 4} volume={0.18} />
            <svg width={1920} height={1080} style={{ position: 'absolute', inset: 0, pointerEvents: 'none' }}>
              <path d={`M720 518 H824 V${midY} H992`} pathLength={1}
                fill="none" stroke={COLORS.brandBg} strokeWidth={4}
                strokeDasharray={1} strokeDashoffset={1 - Math.min(1, progress)} />
              {packetVisible === 1 && (
                <>
                  <circle cx={px} cy={py} r={10} fill="rgba(239, 246, 255, 0.32)" />
                  <circle cx={px} cy={py} r={5} fill={COLORS.surfaceWhite} />
                </>
              )}
            </svg>
            <div style={{
              position: 'absolute', left: 992, top: y, width: 752, padding: 24,
              background: COLORS.surfaceWhite, borderRadius: 16, boxShadow: SHADOWS.level3,
              display: 'flex', gap: 24, alignItems: 'center',
              opacity: Math.min(1, progress),
              translate: `${(1 - progress) * 44}px ${cardBob}px`,
              scale: String(0.94 + 0.06 * Math.min(1, progress)),
            }}>
              <div style={{
                width: 64, height: 64, borderRadius: 14, background: COLORS.brandBg,
                display: 'flex', alignItems: 'center', justifyContent: 'center', flexShrink: 0,
              }}>
                <Icon size={34} color={COLORS.brandPrimary} />
              </div>
              <div>
                <div style={{ font: `700 28px ${FONTS.primary}`, color: COLORS.brandPrimary }}>{name}</div>
                <div style={{ font: `500 22px ${FONTS.secondary}`, color: COLORS.darkSlate }}>{detail}</div>
              </div>
            </div>
          </React.Fragment>
        );
      })}
      <SceneAudioAndCaptions voiceoverFile={voiceoverFile} captions={captions} fallbackText={DEMO_SCENES[11].narration} darkBackground />
    </SaaSStage>
  );
};
