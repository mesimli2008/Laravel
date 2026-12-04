<x-mail::message>
# Welcome, {{ $name }}

Your account is ready. Use the button below to choose your password. This link expires in 60 minutes and can only be used once.

<x-mail::button :url="$setPasswordUrl">
Set your password
</x-mail::button>

If you did not expect this invitation, you can ignore this email.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
