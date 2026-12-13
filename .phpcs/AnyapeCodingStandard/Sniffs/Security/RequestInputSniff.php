<?php
/**
 * Prefer PHP's request input functions over direct access to request globals.
 *
 * @package AnyapeCodingStandard
 */

namespace AnyapeCodingStandard\Sniffs\Security;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;

/** Require an explicit explanation when prepared request globals are necessary. */
final class RequestInputSniff implements Sniff {
	/**
	 * Inspect variable references.
	 *
	 * @return array Token kinds to inspect.
	 */
	public function register() {
		return array( T_VARIABLE, T_DOUBLE_QUOTED_STRING, T_HEREDOC );
	}

	/**
	 * Report direct GET and POST access without rewriting request behavior.
	 *
	 * @param File $phpcs_file File being checked.
	 * @param int  $stack_ptr Variable token.
	 * @return void
	 */
	public function process( File $phpcs_file, $stack_ptr ) {
		$tokens = $phpcs_file->getTokens();
		$token  = $tokens[ $stack_ptr ];
		$names  = array();

		if ( T_VARIABLE === $token['code'] ) {
			$names[] = $token['content'];
		} else {

			$content = $token['content'];

			if ( T_HEREDOC === $token['code'] ) {
				$delimiter = 'ANYAPE_REQUEST_INPUT';

				while ( false !== strpos( $content, $delimiter ) ) {
					$delimiter .= '_';
				}

				$content = '<<<' . $delimiter . "\n" . $content . "\n" . $delimiter . ";\n";
			}

			// PHP distinguishes variables inside strings from literal or escaped text.
			foreach ( token_get_all( '<?php ' . $content . ';' ) as $part ) {

				if ( is_array( $part ) && T_VARIABLE === $part[0] ) {
					$names[] = $part[1];
				}
			}
		}

		foreach ( $names as $name ) {

			if ( in_array( $name, array( '$_POST', '$_GET' ), true ) ) {
				$phpcs_file->addError(
					'Prefer filter_input() over direct access to %s. If direct access is necessary, suppress this error with a specific explanation.',
					$stack_ptr,
					'DirectAccess',
					array( $name )
				);
			}
		}
	}
}
