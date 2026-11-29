import type { SfxName } from '../components/SfxCue';

export type FocusBounds = readonly [left: number, top: number, width: number, height: number];

export type Shot = {
  at: number;
  title: string;
  image: string;
  clip?: string;
  source: readonly [start: number, end?: number];
  focus?: FocusBounds;
  detail?: string;
  reveal?: 'outline' | 'scan' | 'chart';
  steps?: readonly { at: number; label: string }[];
  cue?: { sourceTime: number; sound: SfxName; point?: readonly [x: number, y: number] };
  rate?: number;
};

export type Milestone = { at: number; label: string };

export type FootageEdit = {
  clip: string;
  shots: readonly Shot[];
  milestones?: readonly Milestone[];
};

// `at` follows the narration clock. Source ranges are seconds in the untrimmed recording.
export const EDITS: Readonly<Record<string, FootageEdit>> = {
  'scene-02-auth-rbac': {
    clip: 'clip-01-auth-roles.webm',
    shots: [
      { at: 0, title: 'One shared sign-in', image: 'auth-login.png', source: [5.0, 10.9], focus: [1136, 256, 608, 560], reveal: 'outline' },
      { at: 5.9, title: 'Dedicated portals', detail: 'Admin, Manager, and Sales', image: 'auth-home.png', source: [12.0, 17.2], focus: [232, 120, 1392, 760] },
      { at: 11.1, title: 'Role permissions', image: 'admin-roles.png', source: [24.0, 29.5], focus: [256, 608, 1632, 472] },
    ],
  },
  'scene-03-analytics': {
    clip: 'clip-02-analytics.webm',
    shots: [
      { at: 0, title: 'Live contract metrics', image: 'admin-dashboard.png', source: [31.1, 35.0], reveal: 'outline' },
      { at: 3.8, title: 'Contract trends and status', image: 'admin-dashboard.png', source: [35.5, 41.0], focus: [280, 440, 1616, 408], reveal: 'chart' },
      { at: 8.6, title: 'Burn rate and margin', detail: 'SERMS contract attribution view', image: 'admin-dashboard.png', source: [47.0, 53.8], focus: [272, 248, 1632, 744], reveal: 'outline' },
    ],
  },
  'scene-04-vendors': {
    clip: 'clip-03-vendor-create.webm',
    shots: [
      { at: 0, title: 'Business partners', image: 'admin-partners.png', source: [15.5, 21.0], reveal: 'outline' },
      { at: 3.1, title: 'Partner onboarding', detail: 'Branch, class tier, and contact details', image: 'admin-partners-create.png', source: [35.5, 45.5], focus: [256, 128, 1632, 744], rate: 1.75 },
      { at: 9.1, title: 'Back in the partner directory', image: 'admin-partners-after-create.png', source: [52.5, 59.5], focus: [256, 296, 1632, 736], reveal: 'outline' },
    ],
  },
  'scene-05-ai-vendors': {
    clip: 'clip-04-ai-vendor.webm',
    shots: [
      { at: 0, title: 'AI vendor suggestions', image: 'admin-vendor-suggestions-live.png', source: [22.6, 27.5], reveal: 'outline' },
      { at: 5.4, title: 'Find a relevant supplier', image: 'admin-vendor-suggestions-live.png', source: [24.5, 30.2], focus: [264, 312, 1608, 592], reveal: 'outline' },
      { at: 11.8, title: 'Review and onboard', detail: 'Check the prefilled details before saving.', image: 'admin-vendor-suggestions-review-live.png', source: [30.6, 40.5], focus: [264, 160, 1616, 904], rate: 1.35 },
    ],
  },
  'scene-06-create-contract': {
    clip: 'clip-05-contract-create-ai.webm',
    milestones: [
      { at: 0, label: 'Manual' },
      { at: 3.3, label: 'OCR Import' },
      { at: 13.65, label: 'AI Editor' },
    ],
    shots: [
      { at: 0, title: 'Start with the contract form', image: 'admin-contracts-create.png', source: [0.4, 3.6], reveal: 'outline' },
      { at: 3.3, title: 'Import a document', detail: 'PDF, DOCX, or scan', image: 'manager-ocr-selected.png', source: [3.6, 8.8], focus: [696, 392, 528, 296], reveal: 'outline' },
      { at: 7.0, title: 'Extract contract details', detail: 'Sample contract selected', image: 'manager-ocr-selected.png', source: [13.8, 17.0], focus: [688, 352, 544, 376], reveal: 'scan' },
      { at: 10.15, title: 'Review the populated fields', detail: 'Check extracted details before saving', image: 'admin-contracts-create.png', source: [17.1, 19.0], focus: [256, 128, 1632, 704], reveal: 'outline' },
      { at: 13.65, title: 'Draft in the AI editor', image: 'admin-contracts-editor.png', source: [19.2, 24.5], reveal: 'outline' },
      { at: 17.6, title: 'Attach the draft PDF', image: 'admin-contracts-editor.png', source: [29.4, 33.2], focus: [1392, 48, 528, 296], cue: { sourceTime: 30.86, point: [1824, 135], sound: 'mouse-click' } },
      { at: 20.15, title: 'Contract ready for review', image: 'manager-contract-detail.png', source: [51.5, 56.8] },
    ],
  },
  'scene-07-ai-risk': {
    clip: 'clip-06-ai-risk.webm',
    milestones: [
      { at: 0, label: 'Summary' },
      { at: 10.8, label: 'Findings' },
      { at: 20.7, label: 'Export' },
    ],
    shots: [
      { at: 0, title: 'AI risk assessment', image: 'manager-risk-assessment-live.png', source: [23.1, 25.5] },
      { at: 4.8, title: 'Check the playbook', detail: '14 clauses guide the assessment.', image: 'manager-risk-assessment-live.png', source: [24.6, 27.6], focus: [272, 168, 1616, 224], reveal: 'scan' },
      { at: 10.8, title: 'Find the flagged clause', detail: 'Severity and source excerpt', image: 'manager-risk-assessment-live.png', source: [26.2, 29.4], focus: [304, 440, 1552, 248], reveal: 'outline' },
      { at: 15.3, title: 'See why it matters', detail: 'Explanation and recommended remedy', image: 'manager-risk-assessment-live.png', source: [28.3, 31.8], focus: [304, 608, 1552, 216], reveal: 'outline' },
      { at: 20.7, title: 'Export the assessment', image: 'manager-risk-assessment-live.png', source: [31.5, 33.7], focus: [1344, 72, 576, 240] },
    ],
  },
  'scene-08-workflows': {
    clip: 'clip-07-workflows.webm',
    shots: [
      { at: 0, title: 'Workflows by contract type', image: 'admin-roles-workflows.png', source: [26.8, 31.2], reveal: 'outline' },
      { at: 4.1, title: 'Configure internal approval', detail: 'Sequential or parallel', image: 'admin-workflow-editor-live.png', source: [44.0, 48.0], focus: [528, 312, 576, 488], reveal: 'outline' },
      { at: 10.8, title: 'Assign execution reviewers', image: 'admin-workflow-editor-live.png', source: [47.2, 49.6], focus: [1008, 336, 560, 672], reveal: 'outline' },
      { at: 18.7, title: 'Review the execution stages', detail: 'Manager or CEO confirms signing.', image: 'admin-workflow-editor-live.png', source: [48.2, 50.0], focus: [912, 488, 680, 480] },
    ],
  },
  'scene-09-approval': {
    clip: 'clip-08-approval.webm',
    shots: [
      { at: 0, title: 'Incoming contract requests', image: 'manager-contract-requests.png', source: [23.3, 29.0], reveal: 'outline' },
      { at: 6.1, title: 'Review the submission', image: 'manager-approval-detail-live.png', source: [36.0, 41.8], focus: [256, 80, 1632, 616], reveal: 'outline' },
      {
        at: 12.1, title: 'Record the approval decision', image: 'manager-approval-detail-live.png', source: [39.1, 46.5], focus: [1112, 64, 808, 248], steps: [
          { at: 1.3, label: 'Approve to advance' },
          { at: 3.1, label: 'Give a reason to reject' },
        ]
      },
      { at: 19.9, title: 'Approval unlocks execution', detail: 'Moves approved draft into execution.', image: 'manager-approval-detail-live.png', source: [45.0, 50.4], focus: [280, 80, 1328, 240] },
    ],
  },
  'scene-10-execution-signing': {
    clip: 'clip-09-execution-signing.webm',
    milestones: [
      { at: 0, label: 'SBSI Review' },
      { at: 6.6, label: 'Client Review' },
      { at: 18.2, label: 'For Signing' },
      { at: 27.6, label: 'Signed' },
      { at: 32.0, label: 'Notarized PDF' },
    ],
    shots: [
      { at: 0, title: 'Execution workflow starts', detail: 'Tracker maps SBSI Review through Notarized PDF', image: 'manager-contract-detail.png', source: [57.8, 62.1], focus: [256, 0, 1664, 1080], rate: 1.0, reveal: 'outline' },
      { at: 4.3, title: 'Submit SBSI Review completion', detail: 'Owner triggers stage review · awaits Manager confirmation', image: 'manager-contract-detail.png', source: [63.8, 66.8], focus: [480, 180, 960, 680], rate: 1.3, reveal: 'outline' },
      { at: 6.6, title: 'Advance to Client Review', detail: 'Manager confirms SBSI Review -> owner submits Client Acceptance', image: 'manager-contract-detail.png', source: [150.2, 152.4], focus: [256, 64, 1640, 380], rate: 1.0, reveal: 'outline' },
      {
        at: 8.8, title: 'Reviewer confirms each step', image: 'manager-contract-detail.png', source: [222.0, 224.8], focus: [256, 64, 1640, 380], rate: 0.85, reveal: 'outline', steps: [
          { at: 0.2, label: 'Confirm Client Acceptance' },
          { at: 1.6, label: 'Advance -> For Signing' },
        ]
      },
      { at: 12.1, title: 'Return for revision control', detail: 'Pauses execution with reason · restarts approval on draft edit', image: 'manager-contract-detail.png', source: [122.8, 126.0], focus: [480, 180, 960, 680], rate: 0.55, reveal: 'outline' },
      { at: 18.2, title: 'Choose PDF Upload or E-Sign', detail: 'At For Signing · select Sign in the Application', image: 'manager-contract-detail.png', source: [272.2, 275.4], focus: [480, 160, 960, 720], rate: 0.8, reveal: 'outline' },
      { at: 22.2, title: 'In-App E-Signing workspace', detail: 'Draw signature, place onto approved PDF & submit', image: 'manager-sign-workspace-live.png', clip: 'clip-09b-signed-notarized.webm', source: [22.2, 26.8], focus: [256, 0, 1664, 1080], rate: 0.85, reveal: 'outline' },
      { at: 27.6, title: 'CEO confirms -> Signed', detail: 'Countersigns submission · moves status to Signed', image: 'manager-contract-detail.png', clip: 'clip-09b-signed-notarized.webm', source: [71.8, 75.2], focus: [480, 200, 960, 620], rate: 1.4, reveal: 'outline' },
      { at: 30.0, title: 'Contract marked Signed', detail: 'Primary Signed PDF recorded · unlocks Notarized PDF', image: 'manager-contract-detail.png', clip: 'clip-09b-signed-notarized.webm', source: [96.5, 98.8], focus: [256, 56, 1664, 980], rate: 1.15, reveal: 'outline' },
      { at: 32.0, title: 'Upload Notarized PDF', detail: 'Optional final execution upload with malware scan', image: 'manager-contract-detail.png', clip: 'clip-09b-signed-notarized.webm', source: [121.0, 123.6], focus: [480, 160, 960, 720], rate: 1.0, reveal: 'outline' },
      {
        at: 34.6, title: 'All stages Done & Amendments unlocked', image: 'execution-tracker-complete-live.png', clip: 'clip-09b-signed-notarized.webm', source: [194.2, 197.2], focus: [256, 0, 1664, 1080], rate: 0.9, steps: [
          { at: 0.3, label: 'Status -> Notarized PDF' },
          { at: 1.4, label: 'All 5 Tracker stages Done' },
          { at: 2.3, label: 'Ready for Contract Amendments' },
        ]
      },
    ],
  },
  'scene-11-ops': {
    clip: 'clip-10-ops.webm',
    shots: [
      { at: 0, title: 'Find a contract', image: 'admin-contracts.png', source: [19.2, 22.8], focus: [256, 344, 1632, 488], reveal: 'outline' },
      { at: 4.1, title: 'Track expiry alerts', image: 'admin-notifications.png', source: [33.5, 37.2], focus: [264, 200, 1616, 664], reveal: 'outline' },
      { at: 7.8, title: 'Trace activity in the audit log', image: 'admin-audit-log.png', source: [70.0, 73.5], focus: [256, 200, 1632, 792], reveal: 'outline' },
      { at: 11.15, title: 'Manage contract rules', image: 'admin-system-config.png', source: [90.2, 94.0], rate: 1.35 },
    ],
  },
};
