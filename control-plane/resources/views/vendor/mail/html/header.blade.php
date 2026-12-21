@props(['url'])
<tr>
<td class="header" style="padding: 25px 0; text-align: center;">
<a href="{{ $url }}" style="display: inline-block; color: #166534; font-size: 19px; font-weight: bold; line-height: 28px; text-decoration: none; vertical-align: middle;">
<img src="{{ asset('mail-logo.png') }}" class="logo" width="28" height="28" alt="" style="border: 0; display: inline-block; height: 28px; margin-right: 8px; max-height: 28px; outline: none; text-decoration: none; vertical-align: middle; width: 28px;">
<span style="color: #166534; display: inline-block; vertical-align: middle;">{!! $slot !!}</span>
</a>
</td>
</tr>
