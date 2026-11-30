<?php
/**
 * Check the additional blank lines between PHP statements.
 *
 * @package AnyapeCodingStandard
 */

namespace AnyapeCodingStandard\Sniffs\Formatting;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;
use PHP_CodeSniffer\Util\Tokens;
use AnyapeCodingStandard\Helpers;

require_once dirname( __DIR__, 2 ) . '/Helpers.php';

/** Keep statement groups separate without moving or changing code. */
final class BlankLinesSniff implements Sniff {
	/**
	 * Inspect each PHP file once.
	 *
	 * @return array Token kinds to inspect.
	 */
	public function register() {
		return array( T_OPEN_TAG );
	}

	/**
	 * Check blocks, early returns, and adjacent statement groups.
	 *
	 * @param File $phpcs_file File being checked.
	 * @param int  $stack_ptr Opening PHP token.
	 * @return int End of the file, preventing duplicate passes for template tags.
	 */
	public function process( File $phpcs_file, $stack_ptr ) {
		$helper              = new Helpers( $phpcs_file );
		$tokens              = $helper->tokens;
		$previous_statements = array();

		foreach ( $tokens as $pointer => $token ) {

			if ( in_array( $token['code'], array( T_IF, T_FOREACH, T_FOR, T_TRY ), true ) ) {
				$helper->blank_before( $pointer, 'BeforeControl', 'Leave one blank line before this control statement.' );
			}

			if ( in_array( $token['code'], array( T_RETURN, T_EXIT, T_BREAK, T_CONTINUE ), true ) ) {
				$previous       = $helper->previous( $pointer );
				$end            = $phpcs_file->findEndOfStatement( $pointer );
				$next           = $helper->next( $end );
				$only_statement =
					false !== $previous &&
					false !== $next &&
					T_OPEN_CURLY_BRACKET === $tokens[ $previous ]['code'] &&
					isset( $tokens[ $previous ]['bracket_closer'] ) &&
					$tokens[ $previous ]['bracket_closer'] === $next;

				if ( ! $only_statement && false !== $previous && ! in_array( $tokens[ $previous ]['code'], array( T_COLON, T_OPEN_TAG ), true ) ) {
					$helper->blank_before( $pointer, 'BeforeReturn', 'Leave one blank line before returning, exiting, or leaving the loop.' );
				}
			}

			if ( T_CLOSE_CURLY_BRACKET === $token['code'] && isset( $token['scope_condition'] ) ) {
				$next = $helper->next( $pointer );

				if (
					false !== $next &&
					! in_array( $tokens[ $next ]['code'], array( T_CLOSE_CURLY_BRACKET, T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY, T_COMMA, T_SEMICOLON, T_CLOSE_PARENTHESIS, T_CLOSE_SQUARE_BRACKET, T_CLOSE_SHORT_ARRAY, T_CLOSE_TAG, T_INLINE_HTML ), true ) &&
					! ( T_WHILE === $tokens[ $next ]['code'] && T_DO === $tokens[ $token['scope_condition'] ]['code'] ) &&
					! ( T_FUNCTION === $tokens[ $token['scope_condition'] ]['code'] && $this->is_hook_registration( $helper, $next ) )
				) {
					$helper->blank_before( $next, 'AfterBlock', 'Leave one blank line after the completed block.' );
				}
			}

			if ( T_SEMICOLON !== $token['code'] ) {
				continue;
			}

			$start = $phpcs_file->findStartOfStatement( $pointer );

			if ( false === $start || $phpcs_file->findEndOfStatement( $start ) !== $pointer ) {
				continue;
			}

			$scope = implode( ':', array_keys( $tokens[ $start ]['conditions'] ) );
			$kind  = $this->statement_kind( $helper, $start, $pointer );

			if ( isset( $previous_statements[ $scope ] ) ) {
				list( $last_end, $last_kind ) = $previous_statements[ $scope ];

				if ( $helper->next( $last_end ) === $start && $this->separate( $last_kind, $kind ) ) {
					$helper->blank_before( $start, 'StatementGroups', 'Separate assignments, calls, global declarations, unset operations, and action/filter groups with a blank line.' );
				}
			}

			$previous_statements[ $scope ] = array( $pointer, $kind );
		}

		return $phpcs_file->numTokens; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP_CodeSniffer API property names.
	}

	/**
	 * Identify a direct action or filter registration beside a function declaration.
	 *
	 * @param Helpers $helper Token helpers.
	 * @param int     $pointer First token of the following statement.
	 * @return bool Whether the statement registers a WordPress action or filter.
	 */
	private function is_hook_registration( Helpers $helper, $pointer ) {
		$tokens = $helper->tokens;

		if ( T_NS_SEPARATOR === $tokens[ $pointer ]['code'] ) {
			$pointer = $helper->next( $pointer );
		}

		if (
			false === $pointer ||
			T_STRING !== $tokens[ $pointer ]['code'] ||
			! in_array( strtolower( $tokens[ $pointer ]['content'] ), array( 'add_action', 'add_filter' ), true )
		) {
			return false;
		}

		$next = $helper->next( $pointer );

		return false !== $next && T_OPEN_PARENTHESIS === $tokens[ $next ]['code'];
	}

	/**
	 * Identify complete statements without inspecting calls inside their values.
	 *
	 * @param Helpers $helper Token helpers.
	 * @param int     $start First statement token.
	 * @param int     $end Statement semicolon.
	 * @return string Statement category.
	 */
	private function statement_kind( Helpers $helper, $start, $end ) {
		$tokens = $helper->tokens;
		$first  = $tokens[ $start ]['code'];

		if ( T_GLOBAL === $first || T_UNSET === $first ) {
			return T_GLOBAL === $first ? 'global' : 'unset';
		}

		if ( in_array( $first, array( T_RETURN, T_THROW, T_ECHO, T_EXIT, T_BREAK, T_CONTINUE ), true ) ) {
			return 'other';
		}

		for ( $index = $start; $index < $end; ++$index ) {

			if (
				isset( Tokens::$assignmentTokens[ $tokens[ $index ]['code'] ] ) && // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP_CodeSniffer API property names.
				$tokens[ $index ]['conditions'] === $tokens[ $start ]['conditions'] &&
				( $tokens[ $index ]['nested_parenthesis'] ?? array() ) === ( $tokens[ $start ]['nested_parenthesis'] ?? array() )
			) {
				return 'assignment';
			}
		}

		$next = $helper->next( $start );

		if ( T_STRING === $first && false !== $next && T_OPEN_PARENTHESIS === $tokens[ $next ]['code'] ) {
			$name = strtolower( $tokens[ $start ]['content'] );

			return in_array( $name, array( 'add_action', 'add_filter' ), true ) ? $name : 'call';
		}

		if ( T_NEW === $first ) {
			return 'call';
		}

		if ( in_array( $first, array( T_VARIABLE, T_STRING, T_SELF, T_STATIC, T_PARENT, T_NS_SEPARATOR ), true ) ) {

			for ( $index = $start; $index < $end; ++$index ) {

				if (
					T_OPEN_PARENTHESIS === $tokens[ $index ]['code'] &&
					( $tokens[ $index ]['nested_parenthesis'] ?? array() ) === ( $tokens[ $start ]['nested_parenthesis'] ?? array() )
				) {
					return 'call';
				}
			}
		}

		return 'other';
	}

	/**
	 * Decide which adjacent statement categories need a blank line.
	 *
	 * @param string $previous Previous category.
	 * @param string $current Current category.
	 * @return bool Whether a separator is required.
	 */
	private function separate( $previous, $current ) {

		if ( 'other' === $previous || 'other' === $current ) {
			return false;
		}

		if ( $previous === $current ) {
			return false;
		}

		$calls = array( 'call', 'add_action', 'add_filter' );

		if ( in_array( $previous, $calls, true ) && in_array( $current, $calls, true ) ) {
			return ( 'add_action' === $previous && 'add_filter' === $current ) ||
				( 'add_filter' === $previous && 'add_action' === $current );
		}

		return true;
	}
}
