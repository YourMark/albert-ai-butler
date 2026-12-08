<?php
/**
 * Why a part of a change stays or cannot be reverted.
 *
 * @package Albert
 * @subpackage Undo\Revert
 * @since      1.7.0
 */

namespace Albert\Undo\Revert;

defined( 'ABSPATH' ) || exit;

use Albert\Undo\Recorder;

/**
 * The reason codes a plan gives per part. Stable strings: the screen, the
 * assistant and add-ons read them. Albert owns the wording, so it is one.
 *
 * @api
 * @since 1.7.0
 */
final class Reason {

	public const CHANGED_SINCE    = 'changed_since';
	public const LATER_CHANGE     = 'later_change';
	public const ALREADY_BACK     = 'already_back';
	public const POINT_ITSELF     = 'point_itself';
	public const EXPIRED          = 'expired';
	public const REVISION_GONE    = 'revision_gone';
	public const BLOCKS_UNMATCHED = 'blocks_unmatched';
	public const NO_ANCHOR        = 'no_anchor';
	public const NO_HANDLER       = 'no_handler';
	public const NO_PERMISSION    = 'no_permission';
	public const VERIFY_FAILED    = 'verify_failed';
	public const ERASED           = 'erased';
	public const NO_TRASH         = 'no_trash';
	public const SCREEN_ONLY      = 'screen_only';
	public const WRITE_FAILED     = 'write_failed';
	public const OTHERS_CHANGE    = 'others_change';

	/**
	 * The plain sentence for a reason, for people and assistants alike.
	 *
	 * @param string|null $reason The code.
	 *
	 * @return string|null
	 * @since 1.7.0
	 */
	public static function message( ?string $reason ): ?string {
		return match ( $reason ) {
			null                          => null,
			self::CHANGED_SINCE           => __( 'Changed since by someone else, so it stays as it is now.', 'albert-ai-butler' ),
			self::LATER_CHANGE            => __( 'An assistant changed this again later. Revert that change with it.', 'albert-ai-butler' ),
			self::ALREADY_BACK            => __( 'Already back to how it was.', 'albert-ai-butler' ),
			self::POINT_ITSELF            => __( 'This is the point you go back to, so it stays.', 'albert-ai-butler' ),
			self::EXPIRED                 => __( 'Albert no longer keeps how it was.', 'albert-ai-butler' ),
			self::REVISION_GONE           => __( 'The revision that held the old content is gone.', 'albert-ai-butler' ),
			self::BLOCKS_UNMATCHED        => __( 'The content was rearranged since, so Albert cannot tell which blocks are the assistant\'s.', 'albert-ai-butler' ),
			self::NO_ANCHOR               => __( 'The blocks around a removed block are gone, so Albert cannot tell where it belongs.', 'albert-ai-butler' ),
			self::NO_HANDLER              => __( 'Albert cannot put this kind of change back yet.', 'albert-ai-butler' ),
			self::NO_PERMISSION           => __( 'You cannot change this yourself, so you cannot revert it either.', 'albert-ai-butler' ),
			self::VERIFY_FAILED           => __( 'Written, but it did not read back as it was. Check it.', 'albert-ai-butler' ),
			self::ERASED                  => __( 'The personal data in this change was erased.', 'albert-ai-butler' ),
			self::NO_TRASH                => __( 'This site has no trash, so reverting would delete it for good.', 'albert-ai-butler' ),
			self::SCREEN_ONLY             => __( 'Only the site owner can revert this, in Albert > Changes.', 'albert-ai-butler' ),
			self::WRITE_FAILED            => __( 'WordPress refused to write it back.', 'albert-ai-butler' ),
			self::OTHERS_CHANGE           => __( 'Someone else\'s assistant changed this later. Reverting yours would take out that change too, so only an administrator can revert them, together.', 'albert-ai-butler' ),
			Recorder::REASON_INTERRUPTED  => __( 'The request stopped halfway, so Albert cannot be sure what changed.', 'albert-ai-butler' ),
			Recorder::REASON_RECORD_FAILED => __( 'Albert could not store how this was.', 'albert-ai-butler' ),
			Recorder::REASON_TOO_LARGE    => __( 'This change was too large to keep.', 'albert-ai-butler' ),
			Recorder::REASON_REMOVED      => __( 'Deleted, not changed: Revert does not bring it back.', 'albert-ai-butler' ),
			Recorder::REASON_DIRECT_WRITE => __( 'A plugin changed WordPress data directly, so Albert could not keep the previous value.', 'albert-ai-butler' ),
			Recorder::REASON_OTHER_TABLE  => __( 'Written to a table Albert does not record.', 'albert-ai-butler' ),
			Recorder::REASON_SECRET       => __( 'Passwords and keys are never stored.', 'albert-ai-butler' ),
			Recorder::REASON_FILES        => __( 'Files changed on disk, which Albert cannot put back.', 'albert-ai-butler' ),
			Recorder::REASON_MONEY_MOVED  => __( 'Money moved through a payment provider, which Albert cannot take back.', 'albert-ai-butler' ),
			Recorder::REASON_EMAIL_SENT   => __( 'An email was sent, which Albert cannot unsend.', 'albert-ai-butler' ),
			Recorder::REASON_STOCK_SOLD   => __( 'Stock was sold since, so Albert leaves it as it is now.', 'albert-ai-butler' ),
			Recorder::REASON_WEBHOOK_SENT => __( 'Another service was already told about this change.', 'albert-ai-butler' ),
			default                       => __( 'This cannot be reverted.', 'albert-ai-butler' ),
		};
	}
}
