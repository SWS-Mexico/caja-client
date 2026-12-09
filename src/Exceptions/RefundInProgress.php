<?php

namespace Sws\Caja\Exceptions;

/** 409: ese reembolso se está procesando; reintenta con la misma referencia. */
class RefundInProgress extends CajaException {}
