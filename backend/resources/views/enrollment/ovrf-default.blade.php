<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Official Registration Form</title>
    <style>
        /* US Letter is 612 x 792 pt. The sheet is 540 pt wide and centred: 36 pt margin on each side. */
        @page { margin: 0; }
        body { margin: 0; color: #1f3128; font-family: DejaVu Sans, sans-serif; font-size: 8pt; line-height: 1.3; }
        .sheet { width: 516pt; min-height: 714pt; margin: 26pt 36pt 0; border: .9pt solid #1f3128; padding: 11pt; }
        .header { width: 100%; border-collapse: collapse; border-bottom: 1.6pt solid #1d6b4f; }
        .header { table-layout: fixed; }
        .header td { padding: 0 0 7pt; vertical-align: middle; }
        .brand-cell { width: 364pt; }
        .brand { position: relative; height: 60pt; }
        .school { margin-left: 66pt; padding-top: 5pt; }
        .seal { position: absolute; top: 3pt; left: 0; width: 54pt; height: 54pt; }
        .school-name { margin: 0 0 2pt; font-size: 15pt; font-weight: bold; letter-spacing: .5pt; white-space: nowrap; }
        .school-place { margin: 0 0 3pt; color: #4d6157; font-size: 8.5pt; }
        .school-office { margin: 0; color: #1d6b4f; font-size: 9.5pt; font-weight: bold; letter-spacing: .5pt; text-transform: uppercase; }
        .form-title { width: 148pt; font-size: 10pt; font-weight: bold; line-height: 1.3; text-align: right; text-transform: uppercase; }
        .form-title span { display: block; margin-top: 4pt; color: #4d6157; font-size: 7pt; font-weight: normal; letter-spacing: .3pt; text-transform: none; }
        .term { margin-top: 8pt; border: .6pt solid #7fae97; background: #f2f7f4; padding: 4pt 8pt; font-size: 8.5pt; font-weight: bold; }
        .term-value { margin-left: 10pt; font-weight: normal; }
        table { border-collapse: collapse; table-layout: fixed; width: 100%; }
        .section-heading { border: .6pt solid #7fae97; background: #e8f2ec; color: #1d6b4f; font-size: 8.5pt; font-weight: bold; letter-spacing: .4pt; padding: 3pt 8pt; text-transform: uppercase; }
        .student-heading, .courses-heading { margin-top: 8pt; }
        .student-info td { border: .6pt solid #a6c5b4; border-top: 0; padding: 2.5pt 6pt 3pt; vertical-align: top; }
        .student-info .field-name { display: block; color: #55685e; font-size: 6.8pt; font-weight: bold; letter-spacing: .2pt; text-transform: uppercase; }
        .student-info .field-value { display: block; margin-top: 1pt; overflow-wrap: anywhere; font-size: 8.5pt; }
        .courses th, .courses td { border: .6pt solid #a6c5b4; }
        .courses .column-head th { height: 17pt; background: #dcebe2; font-size: 7.3pt; line-height: 1.15; text-align: center; }
        .courses tbody td { height: 10pt; padding: 1.5pt 4pt; overflow-wrap: anywhere; font-size: 7.8pt; line-height: 1.1; vertical-align: middle; }
        .courses tbody tr:nth-child(even) td { background: #f8fbf9; }
        .courses .center { text-align: center; }
        .courses .total td { height: 12pt; padding: 2pt 6pt; background: #f2f7f4; font-size: 8.5pt; font-weight: bold; text-align: right; }
        .lower { margin-top: 8pt; page-break-inside: avoid; }
        .lower.continued { page-break-before: always; padding-top: 30pt; }
        .left-column { float: left; width: 250pt; }
        .right-column { float: right; width: 250pt; }
        .fees th, .payment th, .pledge-title { border: .6pt solid #7fae97; background: #e8f2ec; color: #1d6b4f; font-size: 8pt; font-weight: bold; padding: 3pt 7pt; text-align: left; text-transform: uppercase; }
        .fees td { height: 8pt; border: .6pt solid #a6c5b4; padding: 1pt 6pt; font-size: 7pt; line-height: 1.1; }
        .fees .fees-total td { border-top: .9pt solid #1d6b4f; font-weight: bold; }
        .fees .fees-total span { float: right; color: #55685e; font-weight: normal; }
        .pledge-body { border: .6pt solid #a6c5b4; border-top: 0; }
        .pledge-copy { padding: 5pt 8pt 6pt; font-size: 7.2pt; line-height: 1.4; }
        .pledge-copy strong { display: block; margin-bottom: 4pt; color: #7a5a12; font-size: 6.8pt; }
        .pledge-copy p { margin: 0; }
        .signature { margin: 30pt 18pt 0; text-align: center; }
        .signature-line { border-top: .6pt solid #1f3128; padding-top: 4pt; font-size: 7.5pt; }
        .stamp { margin: 12pt 18pt 0; border: .6pt dashed #8fa79a; padding: 12pt 0; color: #5d6f65; font-size: 7pt; text-align: center; }
        .payment { margin-top: 8pt; }
        .payment td { height: 10pt; border: .6pt solid #a6c5b4; padding: 1.5pt 6pt; font-size: 7.3pt; line-height: 1.1; }
        .footer { clear: both; margin-top: 8pt; border-top: .6pt solid #a6c5b4; padding-top: 6pt; font-size: 7.3pt; }
        .footer strong { color: #1d6b4f; }
        .footer .generated { float: right; color: #55685e; }
        .validation { clear: both; margin-top: 4pt; color: #4d6157; font-size: 6.6pt; line-height: 1.4; }
    </style>
</head>
<body>
<main class="sheet">
    <table class="header" role="presentation">
        <tr>
            <td class="brand-cell" style="width:364pt"><div class="brand">
                @if ($seal)<img class="seal" src="{{ $seal }}" alt="Colegio de Montalban seal">@endif
                <div class="school">
                <p class="school-name">COLEGIO DE MONTALBAN</p>
                <p class="school-place">Rodriguez, Rizal</p>
                <p class="school-office">Office of the Registrar</p>
                </div></div>
            </td>
            <td class="form-title" style="width:152pt">Official Registration Form<span>Record no. {{ $document['record_id'] }}</span></td>
        </tr>
    </table>

    <div class="term">Academic Year / Term:<span class="term-value">{{ $document['academic_year'] }} · {{ $document['semester'] }} · Section {{ $document['section'] }}</span></div>

    <div class="section-heading student-heading">Student General Information</div>
    <table class="student-info">
        <tbody>
            <tr>
                <td style="width:30%"><span class="field-name">Student ID</span><span class="field-value">{{ $document['student_number'] }}</span></td>
                <td style="width:48%"><span class="field-name">Program</span><span class="field-value">{{ $document['program_code'] }}{{ $document['program'] ? ' — '.$document['program'] : '' }}</span></td>
                <td style="width:22%"><span class="field-name">Student Type</span><span class="field-value">{{ $document['classification'] ? ucfirst($document['classification']) : '' }}</span></td>
            </tr>
            <tr>
                <td><span class="field-name">Student Name</span><span class="field-value">{{ $document['student_name'] }}</span></td>
                <td><span class="field-name">Institute</span><span class="field-value">{{ $document['institute'] }}</span></td>
                <td><span class="field-name">Year Level</span><span class="field-value">{{ $document['year_level'] }}</span></td>
            </tr>
        </tbody>
    </table>

    <div class="section-heading courses-heading">Courses Enrolled</div>
    <table class="courses">
        <thead>
            <tr class="column-head"><th style="width:10%">Code</th><th style="width:34%">Description</th><th style="width:10%">Section</th><th style="width:6%">Lec</th><th style="width:6%">Lab</th><th style="width:8%">Comp<br>Lab</th><th style="width:7%">Units</th><th style="width:7%">Rate</th><th style="width:12%">Course<br>Fees</th></tr>
        </thead>
        <tbody>
            @foreach ($document['subjects'] as $subject)
                <tr>
                    <td>{{ $subject['code'] }}</td><td>{{ $subject['title'] }}</td><td class="center">{{ $subject['section'] }}</td>
                    <td class="center">{{ $subject['lecture_hours'] }}</td><td class="center">{{ $subject['laboratory_hours'] }}</td><td></td>
                    <td class="center">{{ number_format($subject['units'], 1) }}</td><td></td><td></td>
                </tr>
            @endforeach
            @for ($row = count($document['subjects']); $row < 9; $row++)
                <tr><td>&nbsp;</td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>
            @endfor
            <tr class="total"><td colspan="9">Total Units: {{ number_format($document['total_units'], 1) }}</td></tr>
        </tbody>
    </table>

    <div class="lower{{ count($document['subjects']) > 9 ? ' continued' : '' }}">
        <div class="left-column">
            <table class="fees">
                <colgroup><col style="width:70%"><col style="width:30%"></colgroup>
                <thead><tr><th colspan="2">Assessed Fees</th></tr></thead>
                <tbody>
                    @foreach (['Tuition Fee', 'Admission Fee', 'Athletic Fee', 'Computer Fee', 'Cultural Fee', 'Development Fee', 'Guidance Fee', 'Laboratory Fee', 'Library Fee', 'Medical / Dental Fee', 'Registration Fee', 'Other Approved Fees'] as $fee)
                        <tr><td>{{ $fee }}</td><td></td></tr>
                    @endforeach
                    <tr class="fees-total"><td colspan="2">Total Assessed Amount <span>Not yet assessed</span></td></tr>
                </tbody>
            </table>
            <table class="payment">
                <colgroup><col style="width:45%"><col style="width:55%"></colgroup>
                <thead><tr><th colspan="2">Payment Details</th></tr></thead>
                <tbody>
                    <tr><td>Mode of Payment</td><td></td></tr>
                    <tr><td>Amount Paid</td><td></td></tr>
                    <tr><td>Date Paid</td><td></td></tr>
                </tbody>
            </table>
        </div>
        <div class="right-column">
            <div class="pledge-title">Pledge of Admission</div>
            <div class="pledge-body"><div class="pledge-copy"><strong>Provisional wording — Registrar review required</strong><p>In consideration of my admission to Colegio de Montalban and the privileges granted to students, I hereby pledge to abide by and comply with all rules and regulations established by the competent authorities of Colegio de Montalban.</p></div></div>
            <div class="signature"><div class="signature-line">Student signature over printed name</div></div>
            <div class="signature registrar"><div class="signature-line">Registrar signature over printed name</div></div>
            <div class="stamp">Official school stamp / seal</div>
        </div>
    </div>

    <div class="footer"><strong>Physical verification required</strong><span class="generated">Generated {{ $document['generated_at']->format('Y-m-d H:i:s') }}</span></div>
    <div class="validation">Generating, downloading, or printing this form does not constitute Registrar approval. It requires physical verification, student and Registrar signatures, and the official school stamp/seal. {{ $document['financial_status'] }}</div>
</main>
</body>
</html>
