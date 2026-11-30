<?php
/**
 * Check editor diagnostics and whitespace-only corrections.
 *
 * @package Wprus
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- These tests operate only on local temporary files, without WordPress filesystem configuration.

/** Exercise the reusable standard with small independent PHP examples. */
class FormattingRulesTest extends \PHPUnit\Framework\TestCase {
	/**
	 * Load PHP_CodeSniffer from the workspace's installed development tools.
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		require_once dirname( __DIR__, 6 ) . '/.anyape-wp-test-tools/vendor/squizlabs/php_codesniffer/autoload.php';

		if ( ! defined( 'PHP_CODESNIFFER_VERBOSITY' ) ) {
			define( 'PHP_CODESNIFFER_VERBOSITY', 0 );
		}

		if ( ! defined( 'PHP_CODESNIFFER_CBF' ) ) {
			define( 'PHP_CODESNIFFER_CBF', false );
		}

		class_exists( \PHP_CodeSniffer\Util\Tokens::class );
	}

	/**
	 * Correct examples stay clear; incorrect examples report their intended rule.
	 *
	 * @dataProvider examples
	 * @param string $example PHP code after its opening tag, with escaped line breaks.
	 * @param array  $expected Required diagnostic endings, or none for valid code.
	 * @return void
	 */
	public function test_formatting_diagnostics( $example, $expected ) {
		$standard         = dirname( __DIR__, 3 ) . '/.phpcs/AnyapeCodingStandard/ruleset.xml';
		$config           = new \PHP_CodeSniffer\Config( array( '--standard=' . $standard, '--tab-width=4' ) );
		$config->tabWidth = 4; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP_CodeSniffer API property names.
		$ruleset          = new \PHP_CodeSniffer\Ruleset( $config );
		$source           = "<?php\n\n" . str_replace( array( '\\n', '\\t' ), array( "\n", "\t" ), $example ) . "\n";
		$file             = new \PHP_CodeSniffer\Files\DummyFile( $source, $ruleset, $config );

		$file->process();

		$codes = array();

		foreach ( $file->getErrors() as $columns ) {

			foreach ( $columns as $messages ) {

				foreach ( $messages as $message ) {
					$codes[] = substr( $message['source'], strrpos( $message['source'], '.' ) + 1 );
				}
			}
		}

		if ( ! $expected ) {
			$this->assertSame( array(), $codes );

			return;
		}

		foreach ( $expected as $code ) {
			$this->assertContains( $code, $codes );
		}
	}

	/**
	 * Supply valid code and independent violations of each automated rule.
	 *
	 * @return array Named PHP examples and their expected diagnostics.
	 */
	public static function examples() {
		return array(
			'first if'                        => array( 'function example() {\n\tif ($ready) {\n\t\treturn;\n\t}\n}', array( 'BeforeControl' ) ),
			'foreach'                         => array( '$items = array();\nforeach ($items as $item) {\n\tconsume($item);\n}', array( 'BeforeControl' ) ),
			'for'                             => array( '$count = 0;\nfor ($i = 0; $i < $count; ++$i) {\n\tconsume($i);\n}', array( 'BeforeControl' ) ),
			'try'                             => array( '$ready = true;\ntry {\n\twork();\n} catch (Exception $e) {\n\trecover();\n}', array( 'BeforeControl' ) ),
			'return after assignment'         => array( 'function example() {\n\t$value = true;\n\treturn $value;\n}', array( 'BeforeReturn' ) ),
			'exit after call'                 => array( 'finish();\nexit();', array( 'BeforeReturn' ) ),
			'wp_die after call'               => array( 'finish();\nwp_die("message");', array() ),
			'wp_die after assignment'         => array( '$message = "error";\nwp_die($message);', array( 'StatementGroups' ) ),
			'break after assignment'          => array( 'foreach ($items as $item) {\n\t$found = $item;\n\tbreak;\n}', array( 'BeforeReturn' ) ),
			'continue after call'             => array( 'foreach ($items as $item) {\n\trecord($item);\n\tcontinue;\n}', array( 'BeforeReturn' ) ),
			'after completed block'           => array( 'if ($ready) {\n\twork();\n}\n$done = true;', array( 'AfterBlock' ) ),
			'action after function'           => array( 'function example() {\n\treturn true;\n}\nadd_action("start", "example");', array() ),
			'filter after function'           => array( 'function example() {\n\treturn true;\n}\nadd_filter("value", "example");', array() ),
			'qualified action after function' => array( 'function example() {\n\treturn true;\n}\n\\add_action("start", "example");', array() ),
			'action before function'          => array( 'add_action("start", "example");\nfunction example() {\n\treturn true;\n}', array() ),
			'filter before function'          => array( 'add_filter("value", "example");\nfunction example() {\n\treturn true;\n}', array() ),
			'call after function'             => array( 'function example() {\n\treturn true;\n}\nfinish();', array( 'AfterBlock' ) ),
			'action after conditional'        => array( 'if ($ready) {\n\twork();\n}\nadd_action("start", "example");', array( 'AfterBlock' ) ),
			'method after function'           => array( 'function example() {\n\treturn true;\n}\n$object->add_action("start", "example");', array( 'AfterBlock' ) ),
			'assignment then call'            => array( '$value = read();\nsave($value);', array( 'StatementGroups' ) ),
			'call then assignment'            => array( 'start();\n$value = read();', array( 'StatementGroups' ) ),
			'method call'                     => array( '$value = read();\n$object->save($value);', array( 'StatementGroups' ) ),
			'action then filter'              => array( 'add_action("start", "handle");\nadd_filter("value", "adjust");', array( 'StatementGroups' ) ),
			'filter then action'              => array( 'add_filter("value", "adjust");\nadd_action("start", "handle");', array( 'StatementGroups' ) ),
			'global declaration'              => array( 'function example() {\n\tglobal $state;\n\t$value = $state;\n}', array( 'StatementGroups' ) ),
			'unset operation'                 => array( '$value = $data["value"];\nunset($data["value"]);', array( 'StatementGroups' ) ),
			'leading operator'                => array( '$valid =\n\t$first\n\t&& $second;', array( 'OperatorAtEnd' ) ),
			'first condition inline'          => array( '$valid = $first &&\n\t$second;', array( 'AssignmentFirstLine' ) ),
			'condition indentation'           => array( '$valid =\n\t$first &&\n\t\t$second;', array( 'ConditionIndent' ) ),
			'group parentheses'               => array( '$valid =\n\t($first &&\n\t\t$second);', array( 'GroupParentheses' ) ),
			'shared property order'           => array( 'class Example {\n\tpublic $instance;\n\n\tpublic static $shared;\n}', array( 'SharedPropertiesFirst' ) ),
			'property group separator'        => array( 'class Example {\n\tpublic static $shared;\n\tpublic $instance;\n}', array( 'PropertyGroups' ) ),
			'within property group'           => array( 'class Example {\n\tpublic $first;\n\n\tpublic $second;\n}', array( 'WithinPropertyGroup' ) ),
			'constructor order'               => array( 'class Example {\n\tpublic function work() {}\n\n\tpublic function __construct() {}\n}', array( 'ConstructorFirst' ) ),
			'method visibility order'         => array( 'class Example {\n\tprotected function work() {}\n\n\tpublic function save() {}\n}', array( 'PublicMethodsFirst' ) ),
			'valid sole return'               => array( 'function example() {\n\treturn true;\n}', array() ),
			'valid nested if'                 => array( 'function example() {\n\n\tif ($ready) {\n\n\t\tif ($enabled) {\n\t\t\treturn;\n\t\t}\n\t}\n}', array() ),
			'valid assignment calls'          => array( '$first = read();\n$second = read();\n\nsave($first, $second);\nrecord();', array() ),
			'valid hook groups'               => array( 'add_action("first", "one");\nadd_action("second", "two");\n\nadd_filter("value", "adjust");', array() ),
			'valid boolean'                   => array( '$valid =\n\t$first &&\n\t$second;', array() ),
			'valid nested boolean'            => array( '$valid =\n\t$first &&\n\t(\n\t\t$second ||\n\t\t$third\n\t);', array() ),
			'boolean call argument'           => array( '$value = process(\n\t$first && $second\n);', array() ),
			'boolean array value'             => array( '$values = array(\n\t$first && $second,\n);', array() ),
			'conditional value'               => array( '$value = $first && $second\n\t? "yes"\n\t: "no";', array() ),
			'callback argument'               => array( '$value = array_map(\n\tfunction ($item) {\n\t\treturn $item;\n\t},\n\t$items\n);', array() ),
			'attached else'                   => array( 'if ($ready) {\n\twork();\n} else {\n\trecover();\n}', array() ),
			'attached catch finally'          => array( 'try {\n\twork();\n} catch (Exception $e) {\n\trecover();\n} finally {\n\tfinish();\n}', array() ),
			'attached comments'               => array( '$value = read();\n\n// Store the result.\nsave($value);', array() ),
			'missing gap before comment'      => array( '$value = read();\n// Store the result.\nsave($value);', array( 'StatementGroups' ) ),
			'trailing comment'                => array( '$value = read(); // Read it.\nsave($value);', array( 'StatementGroups' ) ),
			'boolean strings'                 => array( '$value = "if (true) { return; } &&";', array() ),
			'documented properties'           => array( 'class Example {\n\t/** First. */\n\tpublic static $first;\n\t/** Second. */\n\tpublic static $second;\n\n\t/** Object. */\n\tpublic $object;\n}', array() ),
			'typed method parameters'         => array( 'class Example {\n\tpublic function example(array $values) {\n\t\treturn $values;\n\t}\n}', array() ),
			'do while connection'             => array( 'do {\n\twork();\n} while ($ready);', array() ),
			'while after block'               => array( 'if ($ready) {\n\twork();\n}\nwhile ($enabled) {\n\trecord();\n}', array( 'AfterBlock' ) ),
			'inline template'                 => array( '?><div><?php if ($ready) : ?>ready<?php endif; ?></div>', array() ),
			'valid class groups'              => array( 'class Example {\n\tpublic static $shared;\n\n\tpublic $first;\n\tpublic $second;\n\n\tpublic function __construct() {}\n\n\tpublic function work() {}\n\n\tprotected function save() {}\n}', array() ),
		);
	}

	/**
	 * Automatic blank-line fixes preserve tokens and settle after one run.
	 *
	 * @return void
	 */
	public function test_blank_line_fixes_preserve_code_and_are_stable() {
		$standard  = dirname( __DIR__, 3 ) . '/.phpcs/AnyapeCodingStandard/ruleset.xml';
		$fixer     = dirname( __DIR__, 6 ) . '/.anyape-wp-test-tools/vendor/bin/phpcbf';
		$temporary = tempnam( sys_get_temp_dir(), 'anyape-formatting-' );

		rename( $temporary, $temporary . '.php' );

		$temporary .= '.php';
		$source     = "<?php\n\nclass Example {\n\tpublic \$first;\n\n\tpublic \$second;\n}\n\nfunction example() {\n\t\$value = read();\n\t// Save it.\n\tsave(\$value);\n\treturn \$value;\n}\n";

		file_put_contents( $temporary, $source );

		try {
			$command = array( PHP_BINARY, $fixer, '--standard=' . $standard, '--tab-width=4', $temporary );

			$this->run_fixer( $command );

			$fixed              = file_get_contents( $temporary );
			$without_whitespace = static function ( $code ) {
				return array_values(
					array_filter(
						token_get_all( $code, TOKEN_PARSE ),
						static function ( $token ) {
							return ! is_array( $token ) || T_WHITESPACE !== $token[0];
						}
					)
				);
			};
			$contents           = static function ( $tokens ) {
				return array_map(
					static function ( $token ) {
						return is_array( $token ) ? array( $token[0], $token[1] ) : $token;
					},
					$tokens
				);
			};

			$this->assertNotSame( $source, $fixed );
			$this->assertSame( $contents( $without_whitespace( $source ) ), $contents( $without_whitespace( $fixed ) ) );
			$this->assertStringContainsString( "read();\n\n\t// Save it.\n\tsave", $fixed );
			$this->assertStringNotContainsString( "\n\t\n", $fixed );
			$this->assertStringContainsString( "public \$first;\n\tpublic \$second;", $fixed );

			$this->run_fixer( $command );
			$this->assertSame( $fixed, file_get_contents( $temporary ) );
		} finally {
			unlink( $temporary );
		}
	}

	/**
	 * Run only the development formatter on the temporary test file.
	 *
	 * @param array $command Program and arguments without a shell.
	 * @return void
	 */
	private function run_fixer( $command ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Run the local checker on a temporary file without a shell.
		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);

		$this->assertIsResource( $process );

		$output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );

		fclose( $pipes[1] );
		fclose( $pipes[2] );

		$status = proc_close( $process );

		$this->assertContains( $status, array( 0, 1 ), $output );
	}
}
