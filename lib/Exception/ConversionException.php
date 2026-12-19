<?php

declare(strict_types=1);

namespace OCA\BookCheck\Exception;

/**
 * FM-29: stable conversion error code + HTTP class.
 */
class ConversionException extends \RuntimeException
{
	public function __construct(
		private string $conversionCode,
		private int $httpStatus = 422,
		string $message = '',
	) {
		parent::__construct($message !== '' ? $message : $conversionCode);
	}

	public function getConversionCode(): string
	{
		return $this->conversionCode;
	}

	public function getHttpStatus(): int
	{
		return $this->httpStatus;
	}
}
