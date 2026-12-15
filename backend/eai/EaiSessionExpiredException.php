<?php

namespace backend\eai;

/**
 * EAI akkaunt-sessiyasi yo'q yoki muddati o'tgan. Qayta urinish foydasiz (kodni odam kiritadi) —
 * job darhol boshqa provayderga o'tadi.
 */
class EaiSessionExpiredException extends \RuntimeException
{
}
