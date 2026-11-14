<?php
/**
 * Exposes GatherPress events through the WordPress Abilities API.
 *
 * Registers a read-only ability so clients that speak the Abilities API — the
 * REST endpoints under `wp-abilities/v1`, WP-CLI, and AI tooling — can ask what
 * is coming up without hard-coding GatherPress's post types or meta keys.
 *
 * @package GatherPress\Core\Event
 * @since 0.36.0
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use WP_Post;

/**
 * Class Abilities.
 *
 * Registers the event abilities with the WordPress Abilities API.
 *
 * @since 0.36.0
 *
 * @phpstan-type UpcomingEvent array{
 *     id: int,
 *     title: string,
 *     url: string,
 *     start: string,
 *     end: string,
 *     timezone: string,
 *     venue: string
 * }
 */
final class Abilities {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Slug of the ability category GatherPress registers its abilities under.
	 *
	 * @since 0.36.0
	 *
	 * @var string
	 */
	public const CATEGORY = 'gatherpress';

	/**
	 * Largest number of events a single call may ask for.
	 *
	 * @since 0.36.0
	 *
	 * @var int
	 */
	public const MAX_EVENTS = 50;

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since 0.36.0
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @since 0.36.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Register the GatherPress ability category.
	 *
	 * The category is shared with the RSVP abilities, and either subsystem can
	 * be the one that boots first, so both register it and whichever runs
	 * second stands down rather than registering it twice.
	 *
	 * @since 0.36.0
	 *
	 * @return void
	 */
	public function register_category(): void {
		if ( wp_has_ability_category( self::CATEGORY ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'GatherPress', 'gatherpress' ),
				'description' => __( 'Read event schedules and RSVP tallies managed by GatherPress.', 'gatherpress' ),
			)
		);
	}

	/**
	 * Register the event abilities.
	 *
	 * The ability is read-only and idempotent, so it is safe for a client to
	 * call speculatively.
	 *
	 * @since 0.36.0
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		wp_register_ability(
			'gatherpress/get-upcoming-events',
			array(
				'label'               => __( 'Get upcoming events', 'gatherpress' ),
				'description'         => __(
					'List the events that have not started yet, soonest first.',
					'gatherpress'
				),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'count' => array(
							'type'        => 'integer',
							'description' => __( 'How many events to return.', 'gatherpress' ),
							'minimum'     => 1,
							'maximum'     => self::MAX_EVENTS,
							'default'     => 5,
						),
					),
				),
				'output_schema'       => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'       => array( 'type' => 'integer' ),
							'title'    => array( 'type' => 'string' ),
							'url'      => array( 'type' => 'string' ),
							'start'    => array(
								'type'        => 'string',
								'format'      => 'date-time',
								'description' => __( 'When the event starts: ISO 8601 in the event\'s timezone, with its UTC offset (e.g. 2026-11-21T19:00:00-05:00).', 'gatherpress' ),
							),
							'end'      => array(
								'type'        => 'string',
								'format'      => 'date-time',
								'description' => __( 'When the event ends: ISO 8601 in the event\'s timezone, with its UTC offset.', 'gatherpress' ),
							),
							'timezone' => array(
								'type'        => 'string',
								'description' => __( 'The event\'s timezone, e.g. America/New_York.', 'gatherpress' ),
							),
							'venue'    => array(
								'type'        => 'string',
								'description' => __( 'The venue name, or empty when the event has no published venue.', 'gatherpress' ),
							),
						),
					),
				),
				'execute_callback'    => array( $this, 'get_upcoming_events' ),
				// The listing is the event archive in another shape: the query runs
				// unauthenticated, WP_Query hands back only what the current viewer
				// could already read, and password-protected events are left out.
				'permission_callback' => '__return_true',
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
					'public'       => true,
					'mcp'          => array(
						'public' => true,
						'type'   => 'tool',
					),
				),
			)
		);
	}

	/**
	 * List upcoming events.
	 *
	 * @since 0.36.0
	 *
	 * @param mixed $input Input passed to the ability.
	 *
	 * @return UpcomingEvent[] Upcoming events, soonest first.
	 */
	public function get_upcoming_events( $input = null ): array {
		$count  = is_array( $input ) ? (int) ( $input['count'] ?? 5 ) : 5;
		$count  = min( max( $count, 1 ), self::MAX_EVENTS );
		$events = array();

		/**
		 * Upcoming event IDs.
		 *
		 * @var int[] $post_ids The query runs with `fields => ids`.
		 */
		$post_ids = Query::get_instance()->get_events_list(
			array(
				'event_list_type' => 'upcoming',
				'number'          => $count,
				// The ability is public, so it never lists a password-protected event's details.
				'has_password'    => false,
			)
		)->posts;

		foreach ( $post_ids as $post_id ) {
			$event    = new Event( $post_id );
			$datetime = $event->get_datetime();

			$events[] = array(
				'id'       => $post_id,
				'title'    => get_the_title( $post_id ),
				'url'      => (string) get_permalink( $post_id ),
				'start'    => self::to_iso8601( (string) $datetime['datetime_start_gmt'], (string) $datetime['timezone'] ),
				'end'      => self::to_iso8601( (string) $datetime['datetime_end_gmt'], (string) $datetime['timezone'] ),
				'timezone' => $datetime['timezone'],
				'venue'    => self::public_venue_name( $post_id, $event ),
			);
		}

		return $events;
	}

	/**
	 * The event's venue name, or '' when it has none or the venue isn't published.
	 * This listing is public, so a draft venue's name is never shown.
	 *
	 * @since 0.37.0
	 *
	 * @param int   $post_id Event post ID.
	 * @param Event $event   Event.
	 * @return string
	 */
	private static function public_venue_name( int $post_id, Event $event ): string {
		$venue_post = Venue_Setup::get_instance()->get_venue_post_from_event_post_id( $post_id );

		if ( $venue_post instanceof WP_Post && 'publish' !== $venue_post->post_status ) {
			return '';
		}

		return (string) ( $event->get_venue_information()['name'] ?? '' );
	}

	/**
	 * A stored UTC datetime as ISO 8601 in the event's timezone, with its offset.
	 *
	 * Plain UTC times next to a timezone name read as local times (midnight UTC
	 * on the 22nd looks like midnight in New York); the offset makes them exact.
	 *
	 * @since 0.37.0
	 *
	 * @param string $gmt      Datetime in UTC, Y-m-d H:i:s.
	 * @param string $timezone Event timezone: a name or an offset like +00:00.
	 * @return string ISO 8601 datetime, or '' when there is none.
	 */
	private static function to_iso8601( string $gmt, string $timezone ): string {
		if ( '' === $gmt ) {
			return '';
		}

		try {
			$zone = new \DateTimeZone( '' !== $timezone ? $timezone : 'UTC' );
		} catch ( \Exception $e ) {
			$zone = new \DateTimeZone( 'UTC' );
		}

		try {
			$utc = new \DateTimeImmutable( $gmt, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return '';
		}

		return $utc->setTimezone( $zone )->format( DATE_ATOM );
	}
}
