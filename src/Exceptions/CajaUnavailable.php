<?php

namespace Sws\Caja\Exceptions;

/** Caja no respondió o respondió 5xx; se puede reintentar con la misma referencia. */
class CajaUnavailable extends CajaException {}
