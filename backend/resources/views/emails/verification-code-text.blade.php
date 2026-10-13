{{-- The plain-text alternative. A code email that only exists as HTML is
     filtered more often and is unreadable in a text-only client. --}}
EUnify - Manuel S. Enverga University Foundation

{{ $heading }}
@if ($name)

Hello {{ $name }},
@endif

{{ $instruction }}
@if ($context)

{{ $context }}
@endif

YOUR CODE: {{ $code }}
@if ($expiresIn)

This code expires in {{ $expiresIn }}. Requesting a new one replaces it.
@endif

Do not share this code with anyone. EUnify staff will never ask you for it.

This is an automated message from EUnify. Please do not reply to it.
