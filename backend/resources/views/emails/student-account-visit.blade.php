@php
    $date = fn (?string $value) => $value ? \Carbon\CarbonImmutable::parse($value)->format('l, F j, Y') : '';
    $time = fn (?string $value) => $value ? \Carbon\CarbonImmutable::createFromFormat('H:i', $value)->format('g:i A') : '';
@endphp
<div style="font-family: Arial, sans-serif; color: #15281f; max-width: 560px;">
    <h1 style="font-size: 20px;">Colegio de Montalban · Registrar</h1>
    <p>Hello {{ $details['full_name'] }},</p>

    @if ($event === 'scheduled')
        <p>Your visit to the Registrar Office about your student account is <strong>scheduled</strong>.</p>
        <div style="border: 2px solid #0f7650; border-radius: 12px; padding: 16px; margin: 16px 0;">
            <p style="margin: 0 0 6px; font-size: 12px; letter-spacing: .08em; text-transform: uppercase; color: #0f7650;"><strong>Show this to the Registrar</strong></p>
            <p style="margin: 0; font-size: 18px;"><strong>{{ $details['full_name'] }}</strong></p>
            <p style="margin: 4px 0;">Student number: <strong>{{ $details['student_number'] }}</strong></p>
            <p style="margin: 4px 0;">Visit: <strong>{{ $date($details['scheduled_date']) }}, {{ $time($details['scheduled_time']) }}</strong></p>
            <p style="margin: 8px 0 0; font-size: 22px; letter-spacing: .12em;">Code <strong>{{ $details['short_code'] }}</strong></p>
        </div>
        <p>Bring your <strong>physical school ID</strong>. The Registrar checks your name and student number in person before correcting your email.</p>
    @elseif ($event === 'resolved')
        <p>The Registrar checked your school ID and updated the email on your enrollment record to <strong>{{ $visit->corrected_email }}</strong>.</p>
        <p>Next, open CDM Portal, choose <strong>Activate student or alumni account</strong>, and enter your student number with that email. You will receive a six-digit code there.</p>
    @elseif ($event === 'declined')
        <p>Your visit request was <strong>declined</strong>.</p>
        <p><strong>Reason:</strong> {{ $details['decline_reason'] }}</p>
        <p>If you still need help, visit the Registrar Office during office hours with your physical school ID.</p>
    @else
        <p>We received your request to visit the Registrar about your student account. Your preferred date, {{ $date($details['preferred_date']) }} ({{ $details['preferred_time'] }}), is <strong>not confirmed yet</strong>. We will e-mail you when the Registrar schedules it.</p>
    @endif

    <p>Reference: <strong>{{ $details['short_code'] }}</strong><br>
        <span style="font-size: 12px; color: #5f7268;">Full reference: {{ $details['reference'] }}</span></p>
    <p><a href="{{ $checkUrl }}" style="color: #0f7650;">Check your visit status</a></p>
    <p style="font-size: 12px; color: #5f7268;">You received this because this address was given as the contact email in a Registrar visit request. If that was not you, you can ignore this message.</p>
</div>
