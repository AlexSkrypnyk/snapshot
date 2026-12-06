# Releasing

Follow this guide to release a new version of this project. It's for maintainers with the Maintain or Admin role on the repository, because the `tags` ruleset lets only those roles create a tag. It covers what a release publishes and the steps to publish a version. To change the code, follow [`CONTRIBUTING.md`](CONTRIBUTING.md).

To change how this project releases, follow [Change the release process](#change-the-release-process).

## What a release publishes

A release publishes a version tag and its release notes. The tag is 3 numbers with an optional suffix, such as `1.2.3` or `1.2.3-rc.1`, with no `v`. Composer reads the code for the new version straight from the tag, so a release attaches no assets.

The `Draft release notes` workflow keeps a draft release, with notes for every pull request merged into `main`.

## Release a version

A release of this project starts on the repository's **Releases** page. Publishing the draft release creates its tag.

To release a version:

1. On the **Releases** page, click **Edit** on the draft release. Without a draft, click **Draft a new release**.
2. Set the tag to the new version on `main`, such as `1.2.3`.
3. Optional: Edit the release notes.
4. Click **Publish release**. GitHub creates the tag.
5. Confirm that the release page shows the release as immutable, and that [Packagist](https://packagist.org/packages/alexskrypnyk/snapshot) lists the new version.

## Change the release process

The maintainers decide how this project releases. To change where a release starts, change the release workflows in `.github/workflows`.

When the process changes, update this guide in the same pull request as the workflow change. Keep these parts of the guide current:

- Where a release starts, and the commands or buttons that start it
- What each workflow publishes, and where
- The secrets and settings each workflow needs
- The checks that confirm a release worked

The [Scaffold release documentation](https://getscaffold.dev/ci/release) explains each release workflow in depth.
