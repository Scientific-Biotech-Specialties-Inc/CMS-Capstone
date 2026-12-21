<?php

namespace App\Http\Controllers;

use App\Models\PlaybookClause;
use App\Services\ContractDocumentClient;
use App\Services\Gemini\GeminiClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class ContractGenerationController extends Controller
{
    public function __construct(
        protected GeminiClient $geminiClient,
        protected ?ContractDocumentClient $documentClient = null,
    ) {
        $this->documentClient ??= app(ContractDocumentClient::class);
    }

    /**
     * POST /api/contracts/generate
     * Generates a playbook-aligned Philippine commercial contract draft anchored
     * to form textfields and cross-referenced against existing approved contracts
     * of the same category, including a formal signature block with signing space
     * and printed signatory name below the signature line.
     */
    public function generate(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'business_partner'            => 'required|string|max:255',
            'category'                    => 'required|string|max:100',
            'item_code'                   => 'required|string|max:50',
            'description'                 => 'required|string|max:1000',
            'serial_number'               => 'required|string|max:50',
            'sbu_number'                  => 'required|string|max:50',
            'region'                      => 'required|string|max:50',
            'start_date'                  => 'required|date',
            'end_date'                    => 'required|date|after:start_date',
            'prs_activity_id'             => 'nullable|integer|min:1',
            'no_monetary_value'           => 'nullable|boolean',
            'contract_value'              => 'required_unless:no_monetary_value,true|nullable|numeric|gt:0|max:999999999999.99',
            'contract_amount'             => 'nullable|string|max:120',
            'payment_terms'               => 'nullable|string|max:120',
            'place_of_execution'          => 'nullable|string|max:150',
            'first_party_signatory_name'  => 'nullable|string|max:150',
            'first_party_signatory_title' => 'nullable|string|max:150',
            'second_party_signatory_name' => 'nullable|string|max:150',
            'second_party_signatory_title'=> 'nullable|string|max:150',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed for contract parameters.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $blueprint = $this->getCategoryBlueprint($data['category']);
        $playbookClauses = $this->loadActivePlaybookClauses();
        $exemplarContext = $this->documentClient->fetchCategoryExemplars($data['category']);

        $playbookInstructions = $playbookClauses->map(fn (PlaybookClause $c) =>
            "- [{$c->clause_code}] {$c->title} ({$c->category}): {$c->standard_text}"
        )->implode("\n");

        $exemplarSummaryText = $this->formatExemplarPromptContext($exemplarContext, $data['category']);

        $firstSigName = trim((string) ($data['first_party_signatory_name'] ?? '')) ?: 'Authorized SBSI Representative';
        $firstSigTitle = trim((string) ($data['first_party_signatory_title'] ?? '')) ?: 'Authorized Corporate Signatory';
        $secondSigName = trim((string) ($data['second_party_signatory_name'] ?? '')) ?: 'Authorized Partner Representative';
        $secondSigTitle = trim((string) ($data['second_party_signatory_title'] ?? '')) ?: 'Authorized Representative';
        $placeOfExec = trim((string) ($data['place_of_execution'] ?? '')) ?: 'Metro Manila, Philippines';
        $isNonMonetary = filter_var($data['no_monetary_value'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $data['no_monetary_value'] = $isNonMonetary;

        if ($isNonMonetary) {
            $contractAmount = 'No fixed monetary value (MOU / Rate Card basis — no monetary consideration specified)';
            $paymentTerms = trim((string) ($data['payment_terms'] ?? '')) ?: 'Not applicable — governed by future purchase orders or rate-card schedules';
            $data['contract_value'] = null;
            $data['contract_amount'] = $contractAmount;
        } else {
            $paymentTerms = trim((string) ($data['payment_terms'] ?? '')) ?: 'Net 30 days from verified invoice receipt';
            $numericValue = (float) $data['contract_value'];
            $contractAmount = 'PHP ' . number_format($numericValue, 2);
            $data['contract_value'] = round($numericValue, 2);
            $data['contract_amount'] = $contractAmount;
        }

        $systemInstruction = "You are senior corporate legal counsel for Scientific Biotech Specialties, Inc. (SBSI), "
            . "a Philippine diagnostics, laboratory equipment, and healthcare solutions enterprise.\n"
            . "Draft a complete, legally balanced commercial agreement between Scientific Biotech Specialties, Inc. (SBSI) "
            . "({$blueprint['party_one_label']}) and {$data['business_partner']} ({$blueprint['party_two_label']}).\n\n"
            . "STRUCTURAL BLUEPRINT FOR '{$blueprint['name']}':\n"
            . "Follow a 3-page layout separated by `<div class=\"crms-page-break\"></div>`:\n"
            . "Page 1: Centered `<h1><strong>{$blueprint['title']}</strong></h1>`, Reference `CONTRACT NO. SBSI-{$data['sbu_number']}-{$data['item_code']}`, `<hr />`, Preamble naming Scientific Biotech Specialties, Inc. (SBSI) and {$data['business_partner']}, {$blueprint['sections']['p1_s1']}, {$blueprint['sections']['p1_s2']} (including exact parameter specification table), {$blueprint['sections']['p1_s3']}.\n"
            . "Page 2: {$blueprint['sections']['p2_s1']}, {$blueprint['sections']['p2_s2']}, {$blueprint['sections']['p2_s3']}, {$blueprint['sections']['p2_s4']}.\n"
            . "Page 3: {$blueprint['sections']['p3_s1']}, {$blueprint['sections']['p3_s2']}, {$blueprint['sections']['p3_s3']} (include a clean 2-column formal signature block with generous blank signing space and printed signatory name below the signature line).\n\n"
            . "MANDATORY SBSI LEGAL PLAYBOOK COMPLIANCE RULES (incorporate EVERY rule cleanly so risk review finds ZERO deviations):\n"
            . ($playbookInstructions !== '' ? $playbookInstructions . "\n\n" : '')
            . ($exemplarSummaryText !== '' ? "HISTORICAL APPROVED CONTRACT BENCHMARKS FOR '{$data['category']}':\n{$exemplarSummaryText}\n\n" : '')
            . "FORMAT RULES:\n"
            . "- No inline font-size, font-family, or background-color styles on text elements.\n"
            . "- Use clean semantic HTML tags (h1, h2, p, table, tbody, tr, th, td, ol, ul, li, strong, em).\n"
            . "- Cite specific Philippine statutes where relevant (RA 10173 Data Privacy Act, RA 9285 ADR Act, FDA Philippines regulations).";

        $userPrompt = "Generate the official {$blueprint['title']} using all provided form inputs:\n"
            . "- Second Party / Business Partner: {$data['business_partner']}\n"
            . "- Contract Type / Category: {$data['category']}\n"
            . "- Item / Service Code: {$data['item_code']}\n"
            . "- Deliverable / Scope Description: {$data['description']}\n"
            . "- Serial / Lot Identification: {$data['serial_number']}\n"
            . "- Strategic Business Unit (SBU): {$data['sbu_number']}\n"
            . "- Operating / Delivery Region: {$data['region']} (Philippines)\n"
            . "- Effective Date (Start Date): {$data['start_date']}\n"
            . "- Expiration Date (End Date): {$data['end_date']}\n"
            . "- Contract Value / Pricing Basis: {$contractAmount}\n"
            . "- Payment Terms: {$paymentTerms}\n"
            . "- Place of Execution: {$placeOfExec}\n"
            . "- SBSI Signatory Name & Title: {$firstSigName} ({$firstSigTitle})\n"
            . "- Partner Signatory Name & Title: {$secondSigName} ({$secondSigTitle})\n"
            . ($isNonMonetary ? "- Non-Monetary Notice: This agreement carries NO fixed monetary consideration (e.g., MOU or Rate Card). Explicitly state that no fixed monetary value is committed in the pricing/consideration clause and parameter table, and do NOT invent a PHP amount or Net-30 billing obligation.\n" : '')
            . (!empty($data['prs_activity_id']) ? "- Associated PRS Activity ID: {$data['prs_activity_id']}\n" : '');

        $responseSchema = [
            'type' => 'OBJECT',
            'properties' => [
                'title'        => ['type' => 'STRING', 'description' => 'Official capitalized title of the agreement.'],
                'summary'      => ['type' => 'STRING', 'description' => '1-2 sentence executive summary referencing the deliverables and playbook safeguards.'],
                'html_content' => ['type' => 'STRING', 'description' => 'Full 3-page semantic HTML contract separated by <div class="crms-page-break"></div>.'],
            ],
            'required' => ['title', 'summary', 'html_content'],
        ];

        $signatureBlockHtml = $this->buildSignatureBlockHtml(
            htmlspecialchars($data['business_partner']),
            $blueprint,
            htmlspecialchars($firstSigName),
            htmlspecialchars($firstSigTitle),
            htmlspecialchars($secondSigName),
            htmlspecialchars($secondSigTitle),
            htmlspecialchars($placeOfExec)
        );

        try {
            $geminiResponse = $this->geminiClient->generateJson($systemInstruction, $userPrompt, $responseSchema);

            if ($geminiResponse && !empty($geminiResponse['html_content'])) {
                $normalizedHtml = $this->ensureSignatureBlock((string) $geminiResponse['html_content'], $signatureBlockHtml);

                return response()->json([
                    'status' => 'success',
                    'source' => 'gemini',
                    'data'   => [
                        'title'        => $geminiResponse['title'] ?? ($blueprint['title'] . ' - ' . $data['business_partner']),
                        'summary'      => $geminiResponse['summary'] ?? '',
                        'html_content' => $normalizedHtml,
                        'metadata'     => $data,
                        'context_used' => [
                            'playbook_clauses_count' => $playbookClauses->count(),
                            'exemplars_referenced'   => (int) ($exemplarContext['count'] ?? 0),
                        ],
                    ],
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Gemini contract generation encountered exception, using fallback generator.', [
                'error' => $e->getMessage(),
            ]);
        }

        $fallback = $this->buildFallbackContract($data, $playbookClauses->all(), $exemplarContext, $signatureBlockHtml);

        return response()->json([
            'status' => 'success',
            'source' => 'template_engine',
            'data'   => [
                'title'        => $fallback['title'],
                'summary'      => $fallback['summary'],
                'html_content' => $fallback['html_content'],
                'metadata'     => $data,
                'context_used' => [
                    'playbook_clauses_count' => $playbookClauses->count(),
                    'exemplars_referenced'   => (int) ($exemplarContext['count'] ?? 0),
                ],
            ],
        ]);
    }

    public function getCategoryBlueprint(string $category): array
    {
        $normalized = strtolower(trim($category));

        if (str_contains($normalized, 'supply')) {
            return [
                'key' => 'supply',
                'name' => 'Supply Contract',
                'title' => 'COMMERCIAL SUPPLY CONTRACT',
                'party_one_label' => 'First Party / Purchaser',
                'party_two_label' => 'Second Party / Supplier',
                'sections' => [
                    'p1_s1' => '1. RECITALS & ENGAGEMENT',
                    'p1_s2' => '2. GOODS SPECIFICATIONS & DELIVERY COMMITMENTS',
                    'p1_s3' => '3. CONTRACT TERM, RENEWAL NOTICE & SUPPLY TIMELINE',
                    'p2_s1' => '4. INSPECTION, ACCEPTANCE & FDA PHILIPPINES COMPLIANCE',
                    'p2_s2' => '5. PURCHASE PRICE, BILLING & NET-30 PAYMENT TERMS',
                    'p2_s3' => '6. LIABILITY CAP, MUTUAL INDEMNIFICATION & WARRANTIES',
                    'p2_s4' => '7. CONFIDENTIALITY (RA 10173), IP OWNERSHIP & NON-EXCLUSIVITY',
                    'p3_s1' => '8. TERMINATION (30-DAY CURE / 60-DAY CONVENIENCE) & FORCE MAJEURE',
                    'p3_s2' => '9. GOVERNING LAW & RA 9285 DISPUTE RESOLUTION',
                    'p3_s3' => '10. EXECUTION & FORMAL SIGNATURES',
                ],
            ];
        }

        if (str_contains($normalized, 'lease')) {
            return [
                'key' => 'lease',
                'name' => 'Equipment Lease',
                'title' => 'EQUIPMENT LEASE AGREEMENT',
                'party_one_label' => 'First Party / Lessee',
                'party_two_label' => 'Second Party / Lessor',
                'sections' => [
                    'p1_s1' => '1. RECITALS & LEASE DEMISE',
                    'p1_s2' => '2. EQUIPMENT IDENTIFICATION & SPECIFICATIONS',
                    'p1_s3' => '3. LEASE TERM, RENEWAL NOTICE & COMMENCEMENT',
                    'p2_s1' => '4. RENTAL CHARGES, SECURITY DEPOSIT & NET-30 BILLING',
                    'p2_s2' => '5. TITLE RETENTION, FDA CLEARANCE & CARE OF EQUIPMENT',
                    'p2_s3' => '6. SLA SUPPORT, LIABILITY CAP & MUTUAL INDEMNIFICATION',
                    'p2_s4' => '7. CONFIDENTIALITY (RA 10173), BACKGROUND IP & RETURN CONDITION',
                    'p3_s1' => '8. TERMINATION (30-DAY CURE / 60-DAY CONVENIENCE) & FORCE MAJEURE',
                    'p3_s2' => '9. GOVERNING LAW & RA 9285 DISPUTE RESOLUTION',
                    'p3_s3' => '10. EXECUTION & FORMAL SIGNATURES',
                ],
            ];
        }

        if (str_contains($normalized, 'maintenance')) {
            return [
                'key' => 'maintenance',
                'name' => 'Equipment Maintenance',
                'title' => 'EQUIPMENT MAINTENANCE & SERVICING AGREEMENT',
                'party_one_label' => 'First Party / Client',
                'party_two_label' => 'Second Party / Maintenance Provider',
                'sections' => [
                    'p1_s1' => '1. RECITALS & APPOINTMENT',
                    'p1_s2' => '2. COVERED EQUIPMENT & SERVICE SPECIFICATIONS',
                    'p1_s3' => '3. AGREEMENT TERM, 60-DAY RENEWAL NOTICE & COVERAGE SCHEDULE',
                    'p2_s1' => '4. PREVENTIVE MAINTENANCE SCHEDULE & SLA REMEDIES',
                    'p2_s2' => '5. REGULATORY COMPLIANCE, WARRANTIES & MUTUAL INDEMNIFICATION',
                    'p2_s3' => '6. SERVICE COMPENSATION (NET 30) & 12-MONTH LIABILITY CAP',
                    'p2_s4' => '7. DATA PRIVACY (RA 10173), BACKGROUND IP & NON-EXCLUSIVITY',
                    'p3_s1' => '8. TERMINATION (30-DAY CURE / 60-DAY CONVENIENCE) & FORCE MAJEURE',
                    'p3_s2' => '9. GOVERNING LAW & RA 9285 ARBITRATION',
                    'p3_s3' => '10. EXECUTION & FORMAL SIGNATURES',
                ],
            ];
        }

        if (str_contains($normalized, 'partnership')) {
            return [
                'key' => 'partnership',
                'name' => 'Partnership Agreement',
                'title' => 'STRATEGIC PARTNERSHIP & COLLABORATION AGREEMENT',
                'party_one_label' => 'First Party / First Partner',
                'party_two_label' => 'Second Party / Second Partner',
                'sections' => [
                    'p1_s1' => '1. RECITALS & MUTUAL PURPOSE',
                    'p1_s2' => '2. STRATEGIC SCOPE & ALLOCATION OF RESPONSIBILITIES',
                    'p1_s3' => '3. PARTNERSHIP DURATION, NON-RENEWAL WINDOW & NON-EXCLUSIVITY',
                    'p2_s1' => '4. CONTRIBUTIONS, NET-30 SETTLEMENT & MUTUAL INDEMNIFICATION',
                    'p2_s2' => '5. JOINT GOVERNANCE, SLA & 12-MONTH LIABILITY CAP',
                    'p2_s3' => '6. BACKGROUND INTELLECTUAL PROPERTY & REGULATORY COMPLIANCE',
                    'p2_s4' => '7. CONFIDENTIALITY, RETENTION & DATA PRIVACY (RA 10173)',
                    'p3_s1' => '8. DISSOLUTION, 30-DAY CURE / 60-DAY NOTICE & FORCE MAJEURE',
                    'p3_s2' => '9. GOVERNING LAW & RA 9285 ARBITRATION',
                    'p3_s3' => '10. EXECUTION & FORMAL SIGNATURES',
                ],
            ];
        }

        $cleanName = trim($category) !== '' ? trim($category) : 'Service Agreement';
        $isDefaultService = $normalized === '' || $normalized === 'service agreement';
        $title = $isDefaultService
            ? 'COMMERCIAL SERVICES AGREEMENT'
            : strtoupper($cleanName) . (preg_match('/\b(agreement|contract)$/i', $cleanName) ? '' : ' AGREEMENT');

        return [
            'key' => 'service',
            'name' => $cleanName,
            'title' => $title,
            'party_one_label' => 'First Party / Client',
            'party_two_label' => 'Second Party / Contractor',
            'sections' => [
                'p1_s1' => '1. RECITALS & APPOINTMENT',
                'p1_s2' => '2. SCOPE OF SERVICES & TECHNICAL SPECIFICATIONS',
                'p1_s3' => '3. CONTRACT TERM, NON-RENEWAL NOTICE & NON-EXCLUSIVITY',
                'p2_s1' => '4. SERVICE LEVEL AGREEMENT (SLA), REGULATORY COMPLIANCE & REMEDIES',
                'p2_s2' => '5. COMPENSATION (NET 30), MUTUAL INDEMNIFICATION & LIABILITY CAP',
                'p2_s3' => '6. DATA PRIVACY (RA 10173), BREACH NOTICE & BACKGROUND IP',
                'p2_s4' => '7. TERMINATION (30-DAY CURE / 60-DAY NOTICE) & FORCE MAJEURE',
                'p3_s1' => '8. GOVERNING LAW & RA 9285 DISPUTE RESOLUTION',
                'p3_s2' => '9. GENERAL PROVISIONS & ENTIRE AGREEMENT',
                'p3_s3' => '10. EXECUTION & FORMAL SIGNATURES',
            ],
        ];
    }

    private function loadActivePlaybookClauses()
    {
        try {
            return PlaybookClause::where('is_active', true)->orderBy('clause_code')->get();
        } catch (\Throwable $e) {
            Log::warning('Could not load PlaybookClause table during contract generation', ['error' => $e->getMessage()]);
            return collect();
        }
    }

    private function formatExemplarPromptContext(array $exemplarContext, string $category): string
    {
        $exemplars = $exemplarContext['exemplars'] ?? [];
        if (empty($exemplars)) {
            return '';
        }

        $lines = [];
        if (!empty($exemplarContext['typical_duration_days'])) {
            $lines[] = "- Typical approved duration for '{$category}': ~{$exemplarContext['typical_duration_days']} days.";
        }
        if (!empty($exemplarContext['common_regions'])) {
            $lines[] = '- Common operating regions in prior approved contracts: ' . implode(', ', $exemplarContext['common_regions']) . '.';
        }
        foreach (array_slice($exemplars, 0, 3) as $ex) {
            $lines[] = sprintf(
                '- Reference %s (SBU %s, %s): %s',
                $ex['contract_code'] ?? 'Contract',
                $ex['sbu_number'] ?? 'N/A',
                $ex['region'] ?? 'Philippines',
                $ex['description'] ?? ''
            );
        }

        return implode("\n", $lines);
    }

    protected function buildFallbackContract(
        array $data,
        array $playbookClauses,
        array $exemplarContext,
        string $signatureBlockHtml
    ): array {
        $blueprint = $this->getCategoryBlueprint($data['category']);
        $partner = htmlspecialchars($data['business_partner']);
        $itemCode = htmlspecialchars($data['item_code']);
        $desc = htmlspecialchars($data['description']);
        $serialNo = htmlspecialchars($data['serial_number']);
        $sbuNo = htmlspecialchars($data['sbu_number']);
        $region = htmlspecialchars($data['region']);
        $startDate = htmlspecialchars($data['start_date']);
        $endDate = htmlspecialchars($data['end_date']);
        $isNonMonetary = filter_var($data['no_monetary_value'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $paymentTerms = htmlspecialchars(trim((string) ($data['payment_terms'] ?? '')) ?: ($isNonMonetary
            ? 'Not applicable — governed by future purchase orders or rate-card schedules'
            : 'Net 30 days from verified invoice receipt'));
        $contractAmount = htmlspecialchars(trim((string) ($data['contract_amount'] ?? '')) ?: ($isNonMonetary
            ? 'No fixed monetary value (MOU / Rate Card basis — no monetary consideration specified)'
            : 'Per approved Purchase Order / Schedule A'));
        $placeOfExec = htmlspecialchars(trim((string) ($data['place_of_execution'] ?? '')) ?: 'Metro Manila, Philippines');

        $exemplarNote = $this->buildExemplarParagraph($exemplarContext, $blueprint['name']);
        $specTable = $this->buildSpecTable($blueprint['key'], $desc, $itemCode, $serialNo, $sbuNo, $region, $startDate, $endDate, $contractAmount, $paymentTerms);
        $page2Html = $this->buildPlaybookAlignedPage2($blueprint, $partner, $itemCode, $region, $paymentTerms, $playbookClauses, $isNonMonetary);
        $page3Html = $this->buildPlaybookAlignedPage3($blueprint, $partner, $placeOfExec, $signatureBlockHtml);

        $firstPartyRole = match ($blueprint['key']) {
            'supply'      => 'Purchaser',
            'lease'       => 'Lessee',
            'partnership' => 'First Partner',
            default       => 'Client',
        };
        $secondPartyRole = match ($blueprint['key']) {
            'supply'      => 'Supplier',
            'lease'       => 'Lessor',
            'maintenance' => 'Maintenance Provider',
            'partnership' => 'Second Partner',
            default       => 'Contractor',
        };

        $html = <<<HTML
<h1 style="text-align: center;"><strong>{$blueprint['title']}</strong></h1>
<p style="text-align: center;"><strong>CONTRACT NO. SBSI-{$sbuNo}-{$itemCode}</strong></p>
<hr />
<p>This <strong>{$blueprint['name']}</strong> (the &ldquo;Agreement&rdquo;) is entered into as of <strong>{$startDate}</strong> at {$placeOfExec}, by and between:</p>
<p><strong>SCIENTIFIC BIOTECH SPECIALTIES, INC. (SBSI)</strong>, a corporation duly organized and existing under the laws of the Republic of the Philippines, with principal offices in Metro Manila, Philippines (hereinafter referred to as &ldquo;First Party&rdquo; or &ldquo;{$firstPartyRole}&rdquo;);</p>
<p style="text-align: center;">- and -</p>
<p><strong>{$partner}</strong>, an entity duly organized and authorized to operate in <strong>{$region}, Philippines</strong> (hereinafter referred to as &ldquo;Second Party&rdquo; or &ldquo;{$secondPartyRole}&rdquo;).</p>

<h2><strong>{$blueprint['sections']['p1_s1']}</strong></h2>
<p><strong>WHEREAS</strong>, SBSI operates healthcare, diagnostic, and technical programs under Strategic Business Unit <strong>{$sbuNo}</strong> requiring compliant deliverables matching established company benchmarks;</p>
<p><strong>WHEREAS</strong>, {$partner} represents that it holds all technical qualifications, personnel, and regulatory clearances required to perform its obligations under this Agreement;</p>
{$exemplarNote}

<h2><strong>{$blueprint['sections']['p1_s2']}</strong></h2>
{$specTable}

<h2><strong>{$blueprint['sections']['p1_s3']}</strong></h2>
<p>This Agreement shall commence on <strong>{$startDate}</strong> and remain effective until <strong>{$endDate}</strong>. No silent or indefinite auto-renewal applies; any extension or non-renewal requires written notice at least sixty (60) days prior to the expiration date. This relationship is non-exclusive and does not restrict SBSI from sourcing alternative qualified partners or suppliers.</p>

<div class="crms-page-break"></div>

{$page2Html}

<div class="crms-page-break"></div>

{$page3Html}
HTML;

        return [
            'title'        => "{$blueprint['title']} - {$data['business_partner']}",
            'summary'      => "Playbook-aligned {$blueprint['name']} between Scientific Biotech Specialties, Inc. (SBSI) and {$data['business_partner']} for {$data['description']} in {$data['region']}.",
            'html_content' => $html,
        ];
    }

    private function buildExemplarParagraph(array $exemplarContext, string $categoryName): string
    {
        $count = (int) ($exemplarContext['count'] ?? 0);
        if ($count <= 0) {
            return '';
        }
        $avgDays = !empty($exemplarContext['typical_duration_days'])
            ? " (historical approved term benchmark: ~{$exemplarContext['typical_duration_days']} days)"
            : '';

        return "<p><em>Cross-Referenced Benchmark: Aligned with {$count} approved {$categoryName} precedent(s) on file{$avgDays}.</em></p>";
    }

    private function buildSpecTable(
        string $key,
        string $desc,
        string $itemCode,
        string $serialNo,
        string $sbuNo,
        string $region,
        string $startDate,
        string $endDate,
        string $contractAmount,
        string $paymentTerms
    ): string {
        $label = match ($key) {
            'supply'      => 'Designated Goods Description',
            'lease'       => 'Leased Equipment Description',
            'maintenance' => 'Covered Equipment & Scope',
            'partnership' => 'Partnership Deliverable / Focus',
            default       => 'Service Deliverable / Scope',
        };

        return <<<HTML
<table class="crms-quill-table" style="width: 100%; border-collapse: collapse; margin-top: 0.5rem; margin-bottom: 0.75rem;">
  <tbody>
    <tr>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1; font-weight: bold; width: 36%;">{$label}</td>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1;">{$desc}</td>
    </tr>
    <tr>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1; font-weight: bold;">Item / SKU / Service Code</td>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1;">{$itemCode}</td>
    </tr>
    <tr>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1; font-weight: bold;">Serial / Batch Identifier</td>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1;">{$serialNo}</td>
    </tr>
    <tr>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1; font-weight: bold;">Strategic Business Unit (SBU)</td>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1;">{$sbuNo}</td>
    </tr>
    <tr>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1; font-weight: bold;">Operational / Delivery Region</td>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1;">{$region}, Philippines</td>
    </tr>
    <tr>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1; font-weight: bold;">Contract Period</td>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1;">{$startDate} to {$endDate}</td>
    </tr>
    <tr>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1; font-weight: bold;">Contract Value &amp; Billing Terms</td>
      <td style="padding: 6px 10px; border: 1px solid #cbd5e1;">{$contractAmount} ({$paymentTerms})</td>
    </tr>
  </tbody>
</table>
HTML;
    }

    private function buildPlaybookAlignedPage2(
        array $bp,
        string $partner,
        string $itemCode,
        string $region,
        string $paymentTerms,
        array $playbookClauses,
        bool $isNonMonetary = false
    ): string {
        $extraClauses = '';
        $coveredPrefixes = ['PAY-01', 'TERM-01', 'LIAB-01', 'IND-01', 'WAR-01', 'REG-01', 'SLA-01', 'DATA-01', 'IP-01', 'RENEW-01', 'EXCL-01', 'FORCE-01', 'DISP-01'];
        $customClauses = array_filter(
            $playbookClauses,
            fn ($c) => !in_array($c->clause_code, $coveredPrefixes, true)
        );
        if (!empty($customClauses)) {
            $items = array_map(fn ($c) => '<li><strong>' . htmlspecialchars($c->title) . ' (' . htmlspecialchars($c->clause_code) . '):</strong> ' . htmlspecialchars($c->standard_text) . '</li>', $customClauses);
            $extraClauses = '<ul>' . implode('', $items) . '</ul>';
        }

        $paymentParagraph = $isNonMonetary
            ? "<p><strong>Consideration &amp; Non-Monetary Basis:</strong> This Agreement carries no fixed monetary value (MOU / Rate Card basis — no monetary consideration specified). Any future billable engagements, pricing, or purchase orders shall be executed separately in writing and mutually signed by both Parties ({$paymentTerms}).</p>"
            : "<p><strong>Payment Terms:</strong> Payment is due within thirty (30) days of verified invoice receipt ({$paymentTerms}). Any late-payment interest shall not exceed statutory caps, and payment terms may not be altered unilaterally without prior written consent signed by both Parties.</p>";

        return <<<HTML
<h2><strong>{$bp['sections']['p2_s1']}</strong></h2>
<ol>
  <li><strong>Performance &amp; Response SLA:</strong> {$partner} shall deliver {$itemCode} deliverables in {$region} within committed response timelines (24-hour acknowledgment and 72-hour resolution for critical issues), with service credits and escalation remedies applied for missed SLA targets.</li>
  <li><strong>Inspection, Warranties &amp; FDA Clearance:</strong> All goods, diagnostics, reagents, and equipment hold valid FDA Philippines registration/clearance and carry a 12-month warranty; defective or non-conforming deliverables shall be repaired or replaced within seven (7) business days at zero cost to SBSI.</li>
</ol>

<h2><strong>{$bp['sections']['p2_s2']}</strong></h2>
{$paymentParagraph}

<h2><strong>{$bp['sections']['p2_s3']}</strong></h2>
<ol>
  <li><strong>Limitation of Liability Cap:</strong> Each Party&rsquo;s aggregate liability is mutually capped at total fees paid or payable in the preceding twelve (12) months, except for liability arising from gross negligence, willful misconduct, or breach of confidentiality obligations.</li>
  <li><strong>Mutual Indemnification:</strong> Each Party shall mutually indemnify the other against third-party claims arising from its own material breach, IP infringement, or negligent or willful acts.</li>
</ol>

<h2><strong>{$bp['sections']['p2_s4']}</strong></h2>
<ol>
  <li><strong>Data Privacy &amp; Retention (RA 10173):</strong> Both Parties shall safeguard personal, laboratory, and business data per Republic Act No. 10173, observe defined retention schedules (maximum 5 years post-term unless legally required), and notify the other Party within seventy-two (72) hours of any suspected security breach.</li>
  <li><strong>Background IP &amp; Non-Exclusivity:</strong> Each Party retains exclusive ownership of pre-existing intellectual property, and neither Party is restricted by broad exclusivity covenants.</li>
</ol>
{$extraClauses}
HTML;
    }

    private function buildPlaybookAlignedPage3(
        array $bp,
        string $partner,
        string $placeOfExec,
        string $signatureBlockHtml
    ): string {
        $s1Title = $bp['sections']['p3_s1'];
        $s2Title = $bp['sections']['p3_s2'];
        $s3Title = $bp['sections']['p3_s3'];

        // Service template uses p3_s1 as Governing Law and p3_s2 as General Provisions (no duplication)
        if ($bp['key'] === 'service') {
            return <<<HTML
<h2><strong>{$s1Title}</strong></h2>
<p><strong>Termination &amp; Force Majeure:</strong> Either Party may terminate for material breach with a thirty (30) day written cure period, or terminate for convenience upon sixty (60) days prior written notice. Neither Party is liable for delays caused by mutual Force Majeure events beyond reasonable control.</p>
<p>This Agreement is governed by Philippine law. Disputes unresolved by good-faith negotiation within thirty (30) days shall be referred to arbitration under Republic Act No. 9285 or competent courts in {$placeOfExec}.</p>

<h2><strong>{$s2Title}</strong></h2>
<p>This Agreement constitutes the complete understanding of the Parties and supersedes prior negotiations. Amendments require written consent signed by authorized representatives of both SBSI and {$partner}.</p>

<h2><strong>{$s3Title}</strong></h2>
<p>IN WITNESS WHEREOF, the Parties have caused this Agreement to be executed by their duly authorized representatives at {$placeOfExec}.</p>
{$signatureBlockHtml}
HTML;
        }

        return <<<HTML
<h2><strong>{$s1Title}</strong></h2>
<p>Either Party may terminate this Agreement for material breach if uncured within thirty (30) days after written notice, or terminate for convenience upon sixty (60) days&rsquo; prior written notice. Mutual Force Majeure excuses performance delays caused by events beyond either Party&rsquo;s reasonable control upon prompt notice.</p>

<h2><strong>{$s2Title}</strong></h2>
<p>This Agreement is governed by the laws of the Republic of the Philippines. Any unresolved dispute may be submitted to binding arbitration under Republic Act No. 9285 (ADR Act) or competent courts in {$placeOfExec}.</p>

<h2><strong>{$s3Title}</strong></h2>
<p>IN WITNESS WHEREOF, the Parties have caused this {$bp['name']} to be executed by their respective authorized representatives at {$placeOfExec}.</p>
{$signatureBlockHtml}
HTML;
    }

    private function buildSignatureBlockHtml(
        string $partner,
        array $bp,
        string $firstSigName,
        string $firstSigTitle,
        string $secondSigName,
        string $secondSigTitle,
        string $placeOfExec
    ): string {
        $roleOne = htmlspecialchars(strtoupper(str_replace('First Party / ', '', $bp['party_one_label'])));
        $roleTwo = htmlspecialchars(strtoupper(str_replace('Second Party / ', '', $bp['party_two_label'])));

        return <<<HTML
<table class="crms-signature-table" data-signature-block="true" style="width: 100%; border: 1px solid #cbd5e1; margin-top: 1.5rem; border-collapse: collapse;">
  <tbody>
    <tr>
      <th style="padding: 10px 12px; border: 1px solid #cbd5e1; text-align: left; width: 50%;">FIRST PARTY ({$roleOne})<br />SCIENTIFIC BIOTECH SPECIALTIES, INC. (SBSI)</th>
      <th style="padding: 10px 12px; border: 1px solid #cbd5e1; text-align: left; width: 50%;">SECOND PARTY ({$roleTwo})<br />{$partner}</th>
    </tr>
    <tr>
      <td style="padding: 12px; border: 1px solid #cbd5e1; vertical-align: bottom; width: 50%;">
        <div class="crms-signature-space" style="height: 64px;">&nbsp;</div>
        <div>________________________________________</div>
        <div><em>Signature over Printed Name</em></div>
        <div><strong>{$firstSigName}</strong></div>
        <div>{$firstSigTitle}</div>
        <div>Scientific Biotech Specialties, Inc. (SBSI)</div>
        <div>Place: {$placeOfExec}</div>
        <div>Date: ________________________</div>
      </td>
      <td style="padding: 12px; border: 1px solid #cbd5e1; vertical-align: bottom; width: 50%;">
        <div class="crms-signature-space" style="height: 64px;">&nbsp;</div>
        <div>________________________________________</div>
        <div><em>Signature over Printed Name</em></div>
        <div><strong>{$secondSigName}</strong></div>
        <div>{$secondSigTitle}</div>
        <div>{$partner}</div>
        <div>Place: {$placeOfExec}</div>
        <div>Date: ________________________</div>
      </td>
    </tr>
  </tbody>
</table>
HTML;
    }

    private function ensureSignatureBlock(string $html, string $canonicalSignatureBlock): string
    {
        if (str_contains($html, 'data-signature-block="true"')) {
            return $html;
        }

        // Replace an existing cramped signature table at the end if Gemini emitted one
        $replaced = preg_replace(
            '/(<h2><strong>10\.[^<]*<\/strong><\/h2>[\s\S]*?)<table[\s\S]*?<\/table>/i',
            '$1' . "\n" . $canonicalSignatureBlock,
            $html,
            1,
            $count
        );

        if ($count > 0 && is_string($replaced)) {
            return $replaced;
        }

        return $html . "\n" . $canonicalSignatureBlock;
    }
}
