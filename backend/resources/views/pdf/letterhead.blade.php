{{-- ADR-152 decision 9: the one letterhead for every PDF document (receipt, KOL statement, commission statement). --}}
<table>
    <tr>
        <td><h1>{{ $title }}</h1></td>
        <td style="text-align: right;"><img src="data:image/png;base64,{{ base64_encode(file_get_contents(resource_path('img/lwf-logo.png'))) }}" alt="LWF" style="height: 34px;"></td>
    </tr>
</table>
