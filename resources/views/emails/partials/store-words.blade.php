{{-- Doc 19 Phase I5: a storefront's own words for this kind of e-mail to
     its customer (Settings → eCommerce), as the business wrote them - a row
     of an order's, return's or refund's e-mail, after what it says and before
     its button, a line along the side it begins on ($end: the one it ends
     on). Nothing without words. --}}
@if (! empty($words))
                    <tr>
                        <td style="padding:16px 32px 0; color:#33354a; font-size:15px; line-height:1.6;">
                            <p style="margin:0; padding:12px 14px; background-color:#f4f6fb; border-{{ $end === 'left' ? 'right' : 'left' }}:3px solid #1d4ed8; border-radius:4px;">{!! nl2br(e($words), false) !!}</p>
                        </td>
                    </tr>
@endif
