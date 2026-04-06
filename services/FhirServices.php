<?php

class FhirService
{
    private string $baseUrl;
    private string $token;

    public function __construct(string $baseUrl, string $token)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->token   = $token;
    }

    public function sendProcedure(array $data): array
    {
        $url = $this->baseUrl . '/Procedure';

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/fhir+json',
                'Accept: application/fhir+json',
                'Authorization: Bearer ' . $this->token
            ],
            CURLOPT_POSTFIELDS     => json_encode($data, JSON_UNESCAPED_SLASHES),
            CURLOPT_TIMEOUT        => 30
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false) {
            throw new Exception('Curl error: ' . curl_error($ch));
        }

        curl_close($ch);

        if ($httpCode >= 400) {
            throw new Exception("FHIR Error $httpCode: $response");
        }

        return [
            'http_code' => $httpCode,
            'raw'       => $response,
            'response'  => json_decode($response, true)
        ];
    }
}
