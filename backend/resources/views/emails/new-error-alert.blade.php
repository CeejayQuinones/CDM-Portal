<div style="font-family: Arial, sans-serif; color: #15281f; max-width: 560px;">
    <h1 style="font-size: 20px;">CDM Portal · System health</h1>
    <p>A new kind of error happened on <strong>{{ $where }}</strong>.</p>
    <div style="border: 1px solid #cfdcd4; border-left: 4px solid #b42318; border-radius: 8px; padding: 12px 16px; margin: 16px 0;">
        <p style="margin: 0 0 6px;"><strong>{{ $kind }}</strong></p>
        <p style="margin: 0 0 6px; font-family: Consolas, monospace; font-size: 13px; white-space: pre-wrap;">{{ $errorMessage }}</p>
        @if ($location)
            <p style="margin: 0; color: #5f7268; font-size: 13px;">Where: {{ $location }}</p>
        @endif
        @if ($path)
            <p style="margin: 0; color: #5f7268; font-size: 13px;">Page or address: {{ $path }}</p>
        @endif
    </div>
    <p>Open the CDM Portal Desktop app as Admin and go to <strong>System health</strong> to see how often it happens and to mark it fixed. You will not get another e-mail about this error unless it comes back after being marked fixed.</p>
    <p style="color: #5f7268; font-size: 12px;">Error #{{ $eventId }} · Personal data such as e-mail addresses and numbers is masked in these reports.</p>
</div>
