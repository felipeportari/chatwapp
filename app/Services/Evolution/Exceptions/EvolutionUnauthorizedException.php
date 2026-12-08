<?php

namespace App\Services\Evolution\Exceptions;

/** 401/403: wrong global key or instance token. */
class EvolutionUnauthorizedException extends EvolutionRequestException {}
