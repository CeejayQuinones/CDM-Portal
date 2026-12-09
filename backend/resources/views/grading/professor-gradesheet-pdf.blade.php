<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 20px 22px 26px; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #152b23; font-family: DejaVu Sans, sans-serif; font-size: 7px; line-height: 1.2; }
        /* Header: the same layout as the Grade Entry page header. */
        .sheet-header { border: 1px solid #9fb3aa; }
        .institution { width: 100%; border-collapse: collapse; background: #0f3d2b; color: #ffffff; border-bottom: 3px solid #c9971c; }
        .institution td { padding: 5px 8px; vertical-align: middle; }
        .institution .seal-cell { width: 46px; padding-right: 0; }
        .seal { width: 42px; height: 42px; }
        .muted { color: #cfe0d7; font-size: 7px; letter-spacing: .3px; }
        .school { display: block; margin: 1px 0; font-family: DejaVu Serif, serif; font-size: 13px; font-weight: 700; letter-spacing: .4px; text-transform: uppercase; }
        .identification { width: 190px; border-left: 1px solid #4f7564; text-align: right; }
        .identification h1 { margin: 1px 0; font-family: DejaVu Serif, serif; font-size: 12px; letter-spacing: 2px; }
        /* Class details (left) fill the full height of the vertical Grading System table (right). */
        .body { width: 100%; border-collapse: collapse; }
        .body td.details { padding: 0; vertical-align: top; }
        .body td.scale-cell { width: 128px; border-left: 1px solid #9fb3aa; padding: 4px 6px 5px; vertical-align: top; }
        .fields { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .fields td { height: 30px; border-right: 1px solid #d4ddd9; border-bottom: 1px solid #d4ddd9; padding: 3px 6px; vertical-align: middle; }
        .fields td.last { border-right: 0; }
        .fields tr.status td { border-bottom: 0; background: #f1f7f4; }
        .label { display: block; color: #145d3d; font-size: 6px; font-weight: 700; letter-spacing: .5px; text-transform: uppercase; }
        .value { display: block; margin-top: 1.5px; font-size: 7.5px; font-weight: 700; }
        .scale-title { margin: 0 0 3px; color: #145d3d; font-size: 6.5px; font-weight: 700; letter-spacing: .6px; text-align: center; text-transform: uppercase; }
        table.scale { width: 100%; border-collapse: collapse; font-size: 6px; line-height: 1.1; }
        .scale th, .scale td { border: 1px solid #c4d1cb; padding: .6px 3px; text-align: center; }
        .scale th { background: #eef3f1; color: #4b5a54; font-size: 5.4px; letter-spacing: .3px; text-transform: uppercase; }
        .scale .grade { font-weight: 700; }
        .scale .passed { background: #f3faf3; }
        .scale .inc { background: #fdf7e0; }
        .scale .failed-band { background: #fdf1ef; }
        .scale .remark { font-weight: 700; letter-spacing: .5px; text-transform: uppercase; vertical-align: middle; }
        .scale .remark.passed { background: #c9ecc6; color: #1d5a22; }
        .scale .remark.inc { background: #f8e3a0; color: #6b4a0e; }
        .scale .remark.failed-band { background: #f5c3bc; color: #8a1f15; }
        .note { border-top: 1px solid #d4ddd9; background: #fbf4df; padding: 3px 6px; color: #4b5a54; font-size: 6px; }
        .note strong { color: #8a6412; }

        .period-title { margin: 7px 0 4px; color: #145d3d; font-size: 10px; font-weight: 700; letter-spacing: .5px; text-transform: uppercase; }
        .legend { float: right; color: #4b5a54; font-size: 7px; font-weight: 400; letter-spacing: 0; text-transform: none; }
        .legend span { display: inline-block; margin-left: 6px; padding: 1px 5px; border: 1px solid; font-weight: 700; }

        table.grades { width: 100%; border-collapse: collapse; }
        .grades th, .grades td { border: 1px solid #aebfb7; padding: 1.5px 3px; text-align: center; vertical-align: middle; }
        .grades thead th { background: #e3efe9; color: #143b2c; font-size: 6.5px; }
        .grades tbody td { font-size: 7px; }
        .grades thead .group { background: #145d3d; color: #ffffff; letter-spacing: .4px; text-transform: uppercase; }
        .grades thead small { display: block; color: #5b6d66; font-size: 6px; font-weight: 400; }
        .grades tbody tr:nth-child(even) td { background: #f5f8f7; }
        .grades .name { text-align: left; }
        .grades .no { width: 20px; }
        .grades .student-number { width: 54px; }
        .grades th.grade-midterm, .grades th.grade-finals, .grades th.grade-final { width: 56px; }

        /* Computed grades get their own colours so they are never mistaken for quiz or activity scores. */
        .grades th.grade-midterm, .legend .grade-midterm { background: #b7791f; border-color: #8a5a12; color: #1f1404; }
        .grades th.grade-finals, .legend .grade-finals { background: #1d5fa8; border-color: #154780; color: #ffffff; }
        .grades th.grade-final, .legend .grade-final { background: #7a1f3d; border-color: #5c162e; color: #ffffff; }
        .grades tbody td.grade-midterm, .grades tbody tr:nth-child(even) td.grade-midterm { background: #fdf1d6; color: #6b4a0e; font-weight: 700; }
        .grades tbody td.grade-finals, .grades tbody tr:nth-child(even) td.grade-finals { background: #e2eefb; color: #143a66; font-weight: 700; }
        .grades tbody td.grade-final, .grades tbody tr:nth-child(even) td.grade-final { background: #f6e3ea; color: #5c162e; font-weight: 700; }
        .failed { color: #a1281d; font-weight: 700; }

        .signatures { width: 100%; margin-top: 22px; border-collapse: collapse; page-break-inside: avoid; }
        .signatures td { width: 50%; padding: 0 30px; text-align: center; vertical-align: bottom; }
        .signature-line { border-top: 1px solid #24382f; padding-top: 3px; font-weight: 700; }
        .class-page.next { page-break-before: always; }
        .footer { margin-top: 10px; color: #63756d; font-size: 6.5px; text-align: center; }
    </style>
</head>
<body>
{{-- One page block per class; a bundle download starts each class on a new page. --}}
@foreach ($pages as $page)
@php extract($page) @endphp
<div @class(['class-page', 'next' => ! $loop->first])>
<section class="sheet-header">
    <table class="institution">
        <tr>
            <td class="seal-cell">@if ($seal)<img class="seal" src="{{ $seal }}" alt="Colegio de Montalban seal">@endif</td>
            <td>
                <span class="muted">Kasiglahan Village, Barangay San Jose, Rodriguez, Rizal, Philippines</span>
                <span class="school">Colegio de Montalban</span>
                <span class="muted">Academic grade-entry workspace</span>
            </td>
            <td class="identification">
                <span class="muted">Professor working copy</span>
                <h1>GRADESHEET</h1>
                <span class="muted">Not an officially released record</span>
            </td>
        </tr>
    </table>
    <table class="body"><tr><td class="details">
    <table class="fields">
        <tr>
            <td><span class="label">Course / Program</span><span class="value">{{ $class['program'] }}</span></td>
            <td><span class="label">Year and Section</span><span class="value">Year {{ $class['year_level'] }} · {{ $class['section'] }}</span></td>
            <td><span class="label">Semester</span><span class="value">{{ $class['semester'] }}</span></td>
            <td class="last"><span class="label">Academic Year</span><span class="value">{{ $class['academic_year'] }}</span></td>
        </tr>
        <tr>
            <td><span class="label">Subject Code</span><span class="value">{{ $class['subject_code'] }}</span></td>
            <td colspan="2"><span class="label">Subject Description</span><span class="value">{{ $class['subject_name'] }}</span></td>
            <td class="last"><span class="label">Total Units</span><span class="value">{{ rtrim(rtrim(number_format((float) $class['units'], 2, '.', ''), '0'), '.') }}</span></td>
        </tr>
        <tr>
            <td colspan="2"><span class="label">Professor</span><span class="value">{{ $professor }}</span></td>
            <td colspan="2" class="last"><span class="label">Institute</span><span class="value">{{ $class['institute'] ?: '—' }}</span></td>
        </tr>
        <tr class="status">
            <td><span class="label">Period</span><span class="value">{{ $periodLabel }}</span></td>
            <td><span class="label">Sheet status</span><span class="value">{{ $sheetStatus }}</span></td>
            <td colspan="2" class="last"><span class="label">Students</span><span class="value">{{ count($students) }}</span></td>
        </tr>
    </table>
    </td>
    @if ($scaleRows)
    @php $band = fn ($tone) => $tone === 'failed' ? 'failed-band' : $tone; @endphp
    <td class="scale-cell">
        <p class="scale-title">Grading System</p>
        <table class="scale">
            <tr><th>Range %</th><th>Grade</th><th>Remarks</th></tr>
            @foreach ($scaleRows as $row)
                <tr>
                    <td class="{{ $band($row['tone']) }}">{{ $row['range'] }}</td><td class="grade {{ $band($row['tone']) }}">{{ $row['grade'] }}</td>
                    @if ($row['span'])<td class="remark {{ $band($row['tone']) }}" rowspan="{{ $row['span'] }}">{{ $row['remark'] }}</td>@endif
                </tr>
            @endforeach
        </table>
    </td>
    @endif
    </tr></table>
    <div class="note"><strong>Note:</strong> Grades are computed from saved scores at the time of download. Unsaved changes are not included. Official grades are those approved and released by the Registrar.</div>
</section>

<div class="period-title">
    {{ $period === 'final' ? 'Final grades' : $periodLabel.' grades' }} · {{ count($students) }} {{ count($students) === 1 ? 'student' : 'students' }}
    <span class="legend">
        @if ($period === 'final')
            <span class="grade-midterm">Midterm Grade</span><span class="grade-final">Final Grade</span>
        @else
            <span class="grade-{{ $period }}">{{ $periodLabel }} Grade</span>
        @endif
    </span>
</div>

<table class="grades">
    <thead>
    @if ($period === 'final')
        <tr>
            <th class="no">No.</th>
            <th class="student-number">Student No.</th>
            <th class="name">Student Name</th>
            <th class="grade-midterm">Midterm Grade</th>
            <th class="grade-final">Final Grade</th>
            <th>Grade Point</th>
            <th>Remarks</th>
        </tr>
    @else
        <tr>
            <th class="group" colspan="3">Student Information</th>
            <th class="grade-{{ $period }}" rowspan="2">{{ $periodLabel }} Grade</th>
            @forelse ($groups as $category => $items)
                <th class="group" colspan="{{ $items->count() }}">{{ $category }}</th>
            @empty
                <th class="group" rowspan="2">No assessments yet</th>
            @endforelse
        </tr>
        <tr>
            <th class="no">No.</th>
            <th class="student-number">Student No.</th>
            <th class="name">Student Name</th>
            @foreach ($groups as $items)
                @foreach ($items as $assessment)
                    <th>{{ $assessment->label }}<small>/ {{ rtrim(rtrim(number_format((float) $assessment->max_score, 2, '.', ''), '0'), '.') }}</small></th>
                @endforeach
            @endforeach
        </tr>
    @endif
    </thead>
    <tbody>
    @forelse ($students as $student)
        <tr>
            <td class="no">{{ $student['number'] }}</td>
            <td class="student-number">{{ $student['student_number'] }}</td>
            <td class="name">{{ $student['student_name'] }}</td>
            @if ($period === 'final')
                <td class="grade-midterm">{{ $student['result']['midterm'] }}</td>
                <td class="grade-final">{{ $student['result']['final'] }}</td>
                <td>{{ $student['result']['grade_point'] }}</td>
                <td @class(['failed' => $student['result']['failed']])>{{ $student['result']['remarks'] }}</td>
            @else
                <td class="grade-{{ $period }}">{{ $student['result'][$period] }}</td>
                @forelse ($groups as $items)
                    @foreach ($items as $assessment)
                        <td>{{ $student['scores'][$assessment->id] !== '' ? $student['scores'][$assessment->id] : '—' }}</td>
                    @endforeach
                @empty
                    <td>—</td>
                @endforelse
            @endif
        </tr>
    @empty
        <tr><td colspan="8">No enrolled students.</td></tr>
    @endforelse
    </tbody>
</table>

<table class="signatures">
    <tr>
        <td><div class="signature-line">{{ $professor }}</div>Professor</td>
        <td><div class="signature-line">&nbsp;</div>Date</td>
    </tr>
</table>
<p class="footer">CDM Portal · Downloaded {{ $generatedAt }} · Professor working copy, not an officially released record.</p>
</div>
@endforeach
</body>
</html>
