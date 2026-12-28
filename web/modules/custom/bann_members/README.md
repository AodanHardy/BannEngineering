# Bann Members

This is an intermediate development stage. Member edits update the live
business immediately; do not use real member accounts until a review workflow
is implemented.

An account administrator can assign the Member role and select a Member
Business on the account edit form. Members can sign in through Drupal's normal
login and visit `/my-business`. Only account administrators can change the
business link. The Member role does not grant media creation, editing or
deletion: members can choose existing images in Media Library, but an
administrator must upload new logos.

On DDEV, run the access regression checks with:

```
ddev drush php:script web/modules/custom/bann_members/tests/member_access.php
```

The test creates temporary accounts and businesses and removes them when it
finishes. It requires an existing published Image media item.
