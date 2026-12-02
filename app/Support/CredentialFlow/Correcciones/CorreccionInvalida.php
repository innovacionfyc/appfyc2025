<?php

namespace App\Support\CredentialFlow\Correcciones;

use RuntimeException;

/** Un dato corregido no pasa las reglas de siempre (por ejemplo, un documento inválido). El mensaje es seguro para mostrarlo al administrador. */
final class CorreccionInvalida extends RuntimeException {}
