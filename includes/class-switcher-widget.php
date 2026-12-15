<?php
/**
 * Language switcher widget.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Switcher_Widget extends WP_Widget {

	public function __construct() {
		parent::__construct( 'tradupress_switcher', __( 'Language switcher (Tradu)', 'tradu' ) );
	}

	public function widget( $args, $instance ) {
		// The wrappers are the markup the theme registered for its sidebar (register_sidebar()).
		echo wp_kses_post( $args['before_widget'] );
		if ( ! empty( $instance['title'] ) ) {
			echo wp_kses_post( $args['before_title'] ) . esc_html( $instance['title'] ) . wp_kses_post( $args['after_title'] );
		}
		echo wp_kses( TraduPress_Switcher::render( array( 'style' => ! empty( $instance['style'] ) ? $instance['style'] : 'list' ) ), TraduPress_Switcher::allowed_html() );
		echo wp_kses_post( $args['after_widget'] );
	}

	private static function styles() {
		return array(
			'list'     => __( 'List', 'tradu' ),
			'dropdown' => __( 'Dropdown', 'tradu' ),
			'inline'   => __( 'Inline codes', 'tradu' ),
		);
	}

	public function form( $instance ) {
		$title = isset( $instance['title'] ) ? $instance['title'] : '';
		$style = isset( $instance['style'] ) ? $instance['style'] : 'list';
		?>
		<p><label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Title', 'tradu' ); ?></label>
		<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" value="<?php echo esc_attr( $title ); ?>"></p>
		<p><label for="<?php echo esc_attr( $this->get_field_id( 'style' ) ); ?>"><?php esc_html_e( 'Style', 'tradu' ); ?></label>
		<select id="<?php echo esc_attr( $this->get_field_id( 'style' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'style' ) ); ?>">
			<?php foreach ( self::styles() as $s => $label ) : ?>
				<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $style, $s ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select></p>
		<?php
	}

	public function update( $new, $old ) {
		return array(
			'title' => sanitize_text_field( isset( $new['title'] ) ? $new['title'] : '' ),
			'style' => sanitize_key( isset( $new['style'] ) ? $new['style'] : 'list' ),
		);
	}
}
