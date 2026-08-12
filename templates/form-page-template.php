<?php
/**
 * Template Name: LocalForm Fullscreen
 * Description: Fullscreen registration form template for LocalForm pages.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$localform_form = LocalForm\Page::get_form_by_query();
if ( ! $localform_form ) {
	get_header();
	echo '<p>' . esc_html__( 'Form not found.', 'localform' ) . '</p>';
	get_footer();
	return;
}
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'localform-page' ); ?>>
	<?php wp_body_open(); ?>

	<main class="localform-main">
		<?php echo LocalForm\Frontend::render_form( $localform_form ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_form() escapes each piece of its own output. ?>
	</main>

	<?php wp_footer(); ?>
</body>
</html>
