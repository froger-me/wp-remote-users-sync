# AnyapeCodingStandard

PHP formatting checks for PHP_CodeSniffer 3.13.x and PHP 8.0 or later.

The checks cover blank lines around statements and blocks, assignment/call groups, action/filter registrations, boolean expressions across several lines, shared/object property groups, and method declaration order. Properties come before methods. Methods follow this order: constructor, magic methods, static public, public instance, static protected, protected instance, static private, private instance. Static methods belong to the class; instance methods belong to individual objects. When both `__get()` and `__set()` exist, `__get()` must immediately precede `__set()`, with no other method between them.

Include the standard in a PHP_CodeSniffer rules file:

```xml
<rule ref="./path/to/AnyapeCodingStandard/ruleset.xml"/>
```

Or run it directly:

```sh
phpcs --standard=./path/to/AnyapeCodingStandard/ruleset.xml example.php
phpcbf --standard=./path/to/AnyapeCodingStandard/ruleset.xml example.php
```

The standard uses four-column tabs and can be combined with other PHP_CodeSniffer standards.

Blank-line problems are fixable. Corrections change only whitespace and retain attached comments. Boolean layout and declaration order are reported without rewriting expressions or moving declarations. Deciding whether assignments belong to different processing steps and applying the prescribed class-section dividers remain manual checks.

Inline PHP within HTML is skipped. PHP-only blocks are checked normally. Comments immediately above a statement stay attached to it; trailing comments stay with the preceding statement.

An `add_action()` or `add_filter()` call may directly precede or follow a named function declaration without a blank line between them. Other statements after a completed block still need a blank line.
