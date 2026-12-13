# Design references

PNG exports of the Locally Figma file, kept here so the implementation can be checked against the design
without access to Figma. The Figma file is the source; re-export a frame when it changes.

| Folder    | Contains                                                                                            |
| --------- | --------------------------------------------------------------------------------------------------- |
| `auth/`   | Sign in, create account, forgot password, and reset password, desktop and mobile, light and dark.   |
| `emails/` | Transactional emails: verify email, password reset, team (workspace) invitation, review assignment. |
| `v1/`     | First email drafts, superseded by `emails/`.                                                        |

File names follow `<screen>-<device>-<theme>.png` for screens and `<email>-<theme>.png` for emails.
Copy, deadlines, and fields in the code win over the pictures: the verify-email export shows a 30-minute
expiry, while the app's links expire after 60 minutes (`config/auth.php`).
