<?php
declare(strict_types=1);

/** Only explicitly sanitized information may cross the publication boundary. */
final class PublicationSubmissionException extends RuntimeException
{
    public function __construct(public readonly string $diagnosticCode, string $message, public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }

    public function diagnostic(): array
    {
        $result=['diagnostic_code'=>$this->diagnosticCode,'message'=>$this->getMessage()];
        if ($this->httpStatus!==null) $result['http_status']=$this->httpStatus;
        return $result;
    }
}
