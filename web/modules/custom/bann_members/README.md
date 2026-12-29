# Bann Members

## Account setup

An account administrator creates the account, assigns the Member role and
selects its Member Business on the account form. Use Drupal's standard new
account notification to send a one-time password setup link; configure and
test email delivery first. Only account administrators can change the link.
Public registration remains disabled.

## Members

Sign in using the Member sign-in link and open My business. Edit the business,
choose **Draft** to save privately or **Needs review** to submit, then select
**Save or submit**. The status on My business shows the latest revision. The
published profile remains visible until staff approve the submission.

Members can select existing images in Media Library but cannot create or edit
media. An administrator must upload a new logo as a separate media item before
it can be selected. Members cannot modify files already used by media.

## Reviewers

An administrator assigns the Network staff role to reviewers. Open **Member
reviews**, select **Review**, and inspect the submitted profile. Choose
**Review and decide**, then select **Published** to approve or **Draft** to
return it for further editing. The review queue only shows current submissions;
an outdated review link is rejected.

## Testing

On DDEV, run the access and workflow regression checks with:

```
ddev drush php:script web/modules/custom/bann_members/tests/member_access.php
```

The test creates temporary accounts, businesses, media and a file and removes
them when it finishes. It requires two existing published Image media items.
