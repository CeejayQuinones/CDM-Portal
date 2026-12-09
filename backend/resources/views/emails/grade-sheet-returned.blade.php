<h1>GRADES RETURNED BY THE REGISTRAR</h1>
<p>Good day{{ $professorName !== '' ? ', '.$professorName : '' }}.</p>
<p>The Registrar returned your {{ $what }} for correction.</p>
<p><strong>Subject:</strong> {{ $subjectLabel }}</p>
<p><strong>Section:</strong> {{ $section }}</p>
<p><strong>Reason:</strong> {{ $reason }}</p>
<p>Open the class in CDM Portal, make the correction, and submit again: <a href="{{ $link }}">{{ $link }}</a></p>
<p>This is an automated message from CDM Portal.</p>
