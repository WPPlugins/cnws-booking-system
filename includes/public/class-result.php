<?php
/** Public Module API result contract. @package CNWSBooking */

namespace CNWSBooking\PublicApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Carries stable machine codes, safe messages, data, and structured context. */
final class Result {
	/** @var bool */ private $success;
	/** @var string */ private $code;
	/** @var string */ private $message;
	/** @var mixed */ private $data;
	/** @var array */ private $context;

	private function __construct( bool $success, string $code, string $message, $data = null, array $context = array() ) {
		$this->success = $success;
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
		$this->context = $context;
	}

	/** Build one successful public result. */
	public static function success( string $code, $data = null, string $message = '', array $context = array() ): self {
		return new self( true, $code, $message, $data, $context );
	}

	/** Build one expected public failure. */
	public static function error( string $code, string $message, array $context = array() ): self {
		return new self( false, $code, $message, null, $context );
	}

	public function is_success(): bool {
		return $this->success;
	}

	public function code(): string {
		return $this->code;
	}

	public function message(): string {
		return $this->message;
	}

	public function data() {
		return $this->data;
	}

	public function context(): array {
		return $this->context;
	}

	/** Return the serialization-safe public shape. */
	public function to_array(): array {
		return array(
			'success' => $this->success,
			'code'    => $this->code,
			'message' => $this->message,
			'data'    => Internal\Payload::normalize( $this->data ),
			'context' => Internal\Payload::normalize( $this->context ),
		);
	}
}
