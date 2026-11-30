<?php
/**
 * Check class member groups without reordering declarations.
 *
 * @package AnyapeCodingStandard
 */

namespace AnyapeCodingStandard\Sniffs\Formatting;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;
use AnyapeCodingStandard\Helpers;

require_once dirname( __DIR__, 2 ) . '/Helpers.php';

/** Keep shared properties, object properties, and method groups in order. */
final class ClassLayoutSniff implements Sniff {
	/**
	 * Inspect named classes and traits.
	 *
	 * @return array Token kinds to inspect.
	 */
	public function register() {
		return array( T_CLASS, T_TRAIT );
	}

	/**
	 * Check only direct class members, ignoring variables inside methods.
	 *
	 * @param File $phpcs_file File being checked.
	 * @param int  $stack_ptr Class declaration.
	 * @return void
	 */
	public function process( File $phpcs_file, $stack_ptr ) {
		$helper = new Helpers( $phpcs_file );
		$tokens = $helper->tokens;

		if ( ! isset( $tokens[ $stack_ptr ]['scope_opener'], $tokens[ $stack_ptr ]['scope_closer'] ) ) {
			return;
		}

		$object_property_seen = false;
		$protected_seen       = false;
		$method_seen          = false;
		$previous_property    = null;

		for ( $pointer = $tokens[ $stack_ptr ]['scope_opener'] + 1; $pointer < $tokens[ $stack_ptr ]['scope_closer']; ++$pointer ) {
			$conditions = $tokens[ $pointer ]['conditions'];

			if ( ! $conditions || array_key_last( $conditions ) !== $stack_ptr ) {
				continue;
			}

			if ( T_VARIABLE === $tokens[ $pointer ]['code'] && empty( $tokens[ $pointer ]['nested_parenthesis'] ) ) {
				$properties = $phpcs_file->getMemberProperties( $pointer );
				$shared     = $properties['is_static'];
				$start      = $phpcs_file->findStartOfStatement( $pointer );
				$anchor     = $helper->anchor( $start );

				if ( $shared && $object_property_seen ) {
					$phpcs_file->addError( 'Declare properties shared by the class before properties belonging to individual objects.', $pointer, 'SharedPropertiesFirst' );
				}

				if ( null !== $previous_property && $helper->next( $previous_property['end'] ) === $start ) {

					if ( $shared !== $previous_property['shared'] ) {
						$helper->blank_before( $start, 'PropertyGroups', 'Separate shared and object property groups with one blank line.' );
					} elseif ( $tokens[ $anchor ]['line'] - $helper->last_line( $previous_property['end'] ) > 1 ) {
						$helper->blank_before( $start, 'WithinPropertyGroup', 'Keep properties within the same group together, with each documentation comment attached.', 0 );
					}
				}

				$previous_property    = array(
					'end'    => $phpcs_file->findEndOfStatement( $pointer ),
					'shared' => $shared,
				);
				$object_property_seen = $object_property_seen || ! $shared;
			}

			if ( T_FUNCTION !== $tokens[ $pointer ]['code'] ) {
				continue;
			}

			$name       = $phpcs_file->getDeclarationName( $pointer );
			$properties = $phpcs_file->getMethodProperties( $pointer );

			if ( '__construct' === $name ) {

				if ( $method_seen ) {
					$phpcs_file->addError( 'Place the constructor before the other methods.', $pointer, 'ConstructorFirst' );
				}
			} elseif ( 'public' === $properties['scope'] && $protected_seen ) {
				$phpcs_file->addError( 'Place public methods before protected methods.', $pointer, 'PublicMethodsFirst' );
			}

			$method_seen    = true;
			$protected_seen = $protected_seen || 'protected' === $properties['scope'];
		}
	}
}
