<?php

namespace Tests;

use App\Services\BehpardashtGateway;
use RuntimeException;

class FakeBehpardashtGateway implements BehpardashtGateway
{
    public array $payResponses = [];
    public array $verifyResponses = [];

    public function payRequest(array $parameters): string
    {
        return $this->next($this->payResponses, 'PayRequest');
    }

    public function verifySettle(array $parameters): string
    {
        return $this->next($this->verifyResponses, 'VerifySettle');
    }

    private function next(array &$responses, string $method): string
    {
        $response = array_shift($responses);
        if ($response instanceof RuntimeException) throw $response;
        if (!is_string($response)) throw new RuntimeException('No fake ' . $method . ' response configured.');
        return $response;
    }
}
