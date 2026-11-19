<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Regla de negocio de vinculaciones incumplida. Su mensaje es funcional y seguro para
 * mostrarlo al usuario; los fallos técnicos (base de datos, infraestructura) nunca usan
 * esta clase y deben propagarse hasta el manejador de excepciones.
 */
class LinkRequestException extends RuntimeException {}
