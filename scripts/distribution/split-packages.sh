#!/usr/bin/env bash
#
# split-packages.sh — A2A Forge monorepo distribution tool.
#
# Splits each package subtree from the canonical monorepo into a clean,
# independently installable Composer package tree, assembles distribution
# metadata, and (optionally) pushes to the package's GitHub repository.
#
# The monorepo is the single source of truth. Package repositories are
# distribution targets only — never independent development sources.
#
# Usage:
#   ./split-packages.sh --all [--push] [--dry-run]
#   ./split-packages.sh --package NAME [--push] [--dry-run]
#
# Options:
#   --all            Process all six packages
#   --package NAME   Process a single package (core, client, client-http,
#                    storage-postgresql, storage-sqlite, mezzio)
#   --push           Push split branches to GitHub destinations (requires URLs)
#   --dry-run        Show what would be done without making changes
#   --help           Show this help
#
# Environment variables (GitHub destination URLs, one per package):
#   A2A_FORGE_CORE_URL, A2A_FORGE_CLIENT_URL, A2A_FORGE_CLIENT_HTTP_URL,
#   A2A_FORGE_STORAGE_SQLITE_URL, A2A_FORGE_MEZZIO_URL
#
# Exit codes:
#   0  Success
#   1  General error / validation failure
#   2  Usage error
#   3  Git operation failure
set -euo pipefail

###############################################################################
# Configuration — package mapping
###############################################################################

# Each entry: "package_name|monorepo_dir|env_var_for_github_url"
# package_name  = Composer package short name (also the GitHub repo name)
# monorepo_dir  = Directory under the monorepo root
# env_var       = Environment variable holding the GitHub destination URL
readonly PACKAGE_MAPPINGS=(
    "core|packages/core|A2A_FORGE_CORE_URL"
    "client-http|packages/client-http|A2A_FORGE_CLIENT_HTTP_URL"
    "client|packages/client|A2A_FORGE_CLIENT_URL"
    "storage-postgresql|packages/storage-postgresql|A2A_FORGE_STORAGE_POSTGRESQL_URL"
    "storage-sqlite|packages/storage-sqlite|A2A_FORGE_STORAGE_SQLITE_URL"
    "mezzio|packages/mezzio|A2A_FORGE_MEZZIO_URL"
)

# Files copied from the monorepo root into every distributed package.
readonly SHARED_METADATA_FILES=(LICENSE CHANGELOG.md SECURITY.md CONTRIBUTING.md)

# Files/dirs never included in a distributed package.
readonly EXCLUDED_NAMES=(vendor composer.lock .phpunit.cache .phpunit.result.cache)

# Split branch prefix maintained inside the monorepo.
readonly SPLIT_BRANCH_PREFIX="dist/"

# Default branch name for newly created package repositories.
readonly DEFAULT_BRANCH="main"

###############################################################################
# State
###############################################################################

DRY_RUN=0
DO_PUSH=0
PACKAGE_NAME=""
MONOREPO_ROOT=""
VERBOSE=0

###############################################################################
# Helpers
###############################################################################

log() {
    if [ "${VERBOSE}" -eq 1 ] || [ "${DRY_RUN}" -eq 1 ]; then
        printf '[split-packages] %s\n' "$*" >&2
    else
        printf '[split-packages] %s\n' "$*" >&2
    fi
}

die() {
    printf '[split-packages] ERROR: %s\n' "$*" >&2
    exit 1
}

usage() {
    sed -n '11,45p' "$0"
    exit 2
}

require_clean_worktree() {
    if ! git diff --quiet || ! git diff --cached --quiet; then
        die "monorepo working tree is dirty; commit or stash changes before distributing"
    fi
}

is_dry_run() {
    [ "${DRY_RUN}" -eq 1 ]
}

# Resolve the GitHub URL for a package from env var, then config fallback.
resolve_github_url() {
    local env_var="$1"
    local url="${!env_var:-}"
    if [ -z "${url}" ]; then
        log "WARNING: no GitHub URL configured for env var ${env_var}"
    fi
    printf '%s' "${url}"
}

# Validate that a package name is known.
validate_package_name() {
    local name="$1"
    for entry in "${PACKAGE_MAPPINGS[@]}"; do
        local pkg
        pkg="${entry%%|*}"
        if [ "${pkg}" = "${name}" ]; then
            return 0
        fi
    done
    return 1
}

# Extract a field from a mapping entry: field index 0=name,1=dir,2=env_var.
mapping_field() {
    local entry="$1"
    local field="$2"
    IFS='|' read -r _ _ _ <<< "${entry}"
    # Reconstruct fields
    local f0 f1 f2
    f0="${entry%%|*}"
    local rest="${entry#*|}"
    f1="${rest%%|*}"
    f2="${rest#*|}"
    case "${field}" in
        0) printf '%s' "${f0}" ;;
        1) printf '%s' "${f1}" ;;
        2) printf '%s' "${f2}" ;;
    esac
}

find_mapping() {
    local name="$1"
    for entry in "${PACKAGE_MAPPINGS[@]}"; do
        local pkg
        pkg="${entry%%|*}"
        if [ "${pkg}" = "${name}" ]; then
            printf '%s' "${entry}"
            return 0
        fi
    done
    return 1
}

###############################################################################
# Composer manifest cleaning
###############################################################################

# Remove the local `repositories` path-repo section from a package composer.json
# so the distributed package resolves sibling packages through normal Composer
# repository resolution instead of monorepo-relative paths.
clean_composer_json() {
    local src_file="$1"
    local out_file="$2"

    if ! python3 -c "
import json, sys
with open('${src_file}') as f:
    data = json.load(f)
# Remove development-only path repositories; distributed packages must not
# depend on monorepo-relative paths.
data.pop('repositories', None)
with open('${out_file}', 'w') as f:
    json.dump(data, f, indent=4)
    f.write('\n')
" 2>/dev/null; then
        die "failed to clean composer.json: ${src_file}"
    fi
    log "  cleaned composer.json (removed local path repositories)"
}

###############################################################################
# Git subtree split
###############################################################################

# Generate a split branch for a package using `git subtree split`.
# Returns the split commit hash.
generate_split() {
    local package_name="$1"
    local package_dir="$2"
    local branch="${SPLIT_BRANCH_PREFIX}${package_name}"

    # The package directory must exist in committed history for subtree split.
    # Uncommitted/migrated content (e.g. a just-moved packages/core/) must be
    # committed to the monorepo before distribution can split it.
    if ! git rev-parse --verify "HEAD:${package_dir}" >/dev/null 2>&1; then
        die "package directory ${package_dir} not found in any commit; commit the monorepo changes first"
    fi

    log "generating subtree split for ${package_name} (prefix=${package_dir})"

    local split_raw split_commit
    if ! split_raw=$(git subtree split --prefix="${package_dir}" --annotate="${package_name}" 2>&1); then
        die "git subtree split failed for ${package_name} (prefix=${package_dir})"
    fi
    # git subtree split prints progress with \r (no \n); the commit hash is a
    # 40-char hex string on the final line. Extract it robustly.
    split_commit="$(printf '%s\n' "${split_raw}" | grep -oE '[0-9a-f]{40}' | tail -1)"

    if [ -z "${split_commit}" ]; then
        die "git subtree split produced no commit for ${package_name}"
    fi

    log "  split commit: ${split_commit}"

    if is_dry_run; then
        log "  [dry-run] would update branch ${branch} to ${split_commit}"
        printf '%s' "${split_commit}"
        return 0
    fi

    # Update (or create) the split branch. We use update-ref to avoid
    # checkout noise; the branch is a ref, not a working branch.
    git update-ref "refs/heads/${branch}" "${split_commit}" \
        || die "failed to update split branch ${branch}"

    printf '%s' "${split_commit}"
}

###############################################################################
# Package tree assembly
###############################################################################

# Assemble a clean package repository tree in a temporary directory.
# The tree contains: src/, tests/, composer.json (cleaned), README.md,
# LICENSE, CHANGELOG.md, SECURITY.md, CONTRIBUTING.md.
assemble_package_tree() {
    local package_name="$1"
    local package_dir="$2"
    local split_commit="$3"
    local work_dir="$4"

    local pkg_root="${work_dir}/${package_name}"
    rm -rf "${pkg_root}"
    mkdir -p "${pkg_root}"

    log "assembling package tree at ${pkg_root}"

    # Export the split commit's content. The subtree split tree is already
    # re-rooted (packages/<name>/ is the repository root), so no pathspec is
    # needed — archive the whole tree.
    git archive "${split_commit}" \
        | tar -x -C "${pkg_root}" \
        || die "failed to export subtree content for ${package_name}"
    log "  exported subtree content from ${split_commit}"

    # Strip excluded artifacts from the exported tree.
    for name in "${EXCLUDED_NAMES[@]}"; do
        if [ -e "${pkg_root}/${name}" ]; then
            rm -rf "${pkg_root}/${name}"
            log "  removed ${name} from package tree"
        fi
    done

    # Clean the composer.json (remove local path repositories).
    if [ -f "${pkg_root}/composer.json" ]; then
        clean_composer_json "${pkg_root}/composer.json" "${pkg_root}/composer.json"
    else
        die "package ${package_name} has no composer.json after split"
    fi

    # Copy shared metadata from monorepo root (if present and not already in package).
    for file in "${SHARED_METADATA_FILES[@]}"; do
        if [ -f "${MONOREPO_ROOT}/${file}" ] && [ ! -f "${pkg_root}/${file}" ]; then
            cp "${MONOREPO_ROOT}/${file}" "${pkg_root}/${file}"
            log "  copied ${file} from monorepo root"
        fi
    done

    # Verify package-specific README exists.
    if [ ! -f "${pkg_root}/README.md" ]; then
        die "package ${package_name} is missing README.md (required for distribution)"
    fi

    log "  package tree assembled: src/, tests/, composer.json, README.md, metadata"
    printf '%s' "${pkg_root}"
}

###############################################################################
# Validation
###############################################################################

# Validate the assembled package tree.
validate_package_tree() {
    local pkg_root="$1"
    local package_name="$2"

    log "validating package tree: ${pkg_root}"

    # 1. composer.json is valid JSON and has the right name.
    if ! python3 -c "
import json, sys
with open('${pkg_root}/composer.json') as f:
    data = json.load(f)
expected = 'a2a-forge/${package_name}'
actual = data.get('name', '')
if actual != expected:
    print(f'composer.json name mismatch: expected={expected} actual={actual}', file=sys.stderr)
    sys.exit(1)
# No local path repositories allowed.
if data.get('repositories'):
    print('composer.json still contains local path repositories', file=sys.stderr)
    sys.exit(1)
if 'php' not in data.get('require', {}):
    print('composer.json missing php constraint', file=sys.stderr)
    sys.exit(1)
" 2>/dev/null; then
        die "composer.json validation failed for ${package_name}"
    fi
    log "  composer.json valid (name=a2a-forge/${package_name}, no path repos)"

    # 2. Required directories present.
    for dir in src tests; do
        if [ ! -d "${pkg_root}/${dir}" ]; then
            die "package ${package_name} missing required directory: ${dir}"
        fi
    done
    log "  src/ and tests/ present"

    # 3. Required metadata files present.
    for file in README.md LICENSE; do
        if [ ! -f "${pkg_root}/${file}" ]; then
            die "package ${package_name} missing required file: ${file}"
        fi
    done
    log "  README.md and LICENSE present"

    # 4. No unrelated packages present.
    for entry in "${PACKAGE_MAPPINGS[@]}"; do
        local other
        other="${entry%%|*}"
        if [ "${other}" != "${package_name}" ]; then
            if [ -d "${pkg_root}/packages/${other}" ] || [ -f "${pkg_root}/${other}" ]; then
                die "package ${package_name} contains unrelated package: ${other}"
            fi
        fi
    done
    log "  no unrelated packages present"

    # 5. PSR-4 autoload namespace matches directory structure.
    local expected_ns
    case "${package_name}" in
        core) expected_ns="A2aForge\\\\Core\\\\" ;;
        client) expected_ns="A2aForge\\\\Client\\\\Protocol\\\\" ;;
        client-http) expected_ns="A2aForge\\\\Client\\\\Http\\\\" ;;
        storage-postgresql) expected_ns="A2aForge\\\\Storage\\\\PostgreSql\\\\" ;;
        storage-sqlite) expected_ns="A2aForge\\\\Storage\\\\Sqlite\\\\" ;;
        mezzio) expected_ns="A2aForge\\\\Mezzio\\\\" ;;
    esac
    if [ -n "${expected_ns}" ]; then
        if ! grep -Fq "${expected_ns}" "${pkg_root}/composer.json" 2>/dev/null; then
            die "package ${package_name} composer.json missing PSR-4 namespace ${expected_ns}"
        fi
        log "  PSR-4 namespace ${expected_ns} present in composer.json"
    fi

    log "  validation PASSED for ${package_name}"
}

###############################################################################
# GitHub push
###############################################################################

push_to_github() {
    local package_name="$1"
    local package_dir="$2"
    local github_url="$3"
    local pkg_root="$4"
    local branch="${SPLIT_BRANCH_PREFIX}${package_name}"

    if [ -z "${github_url}" ]; then
        die "cannot push ${package_name}: no GitHub URL configured (set A2A_FORGE_*_URL)"
    fi

    log "pushing ${package_name} to ${github_url}"

    if is_dry_run; then
        log "  [dry-run] would push cleaned tree to ${github_url}"
        return 0
    fi

    # Add remote if not already present (use a throwaway remote name).
    local remote_name="a2a-forge-dist-${package_name}"
    if ! git remote get-url "${remote_name}" >/dev/null 2>&1; then
        git remote add "${remote_name}" "${github_url}" \
            || die "failed to add remote ${remote_name} for ${package_name}"
    fi

    # Fetch to check if the destination already has content.
    if ! git fetch "${remote_name}" "${DEFAULT_BRANCH}" >/dev/null 2>&1; then
        log "  destination ${DEFAULT_BRANCH} not reachable; will push as new branch"
    fi

    # Two-parent distribution merge commit strategy:
    #   parent1 = previous package repository HEAD (preserves package history)
    #   parent2 = current monorepo subtree split commit (preserves subtree history)
    #   tree    = assembled distribution tree (includes shared metadata)
    #
    # This ensures fast-forward pushes and preserves both histories.

    # Fetch remote to obtain previous package HEAD.
    local remote_name="a2a-forge-dist-${package_name}"
    if ! git remote get-url "${remote_name}" >/dev/null 2>&1; then
        git remote add "${remote_name}" "${github_url}" \
            || die "failed to add remote ${remote_name} for ${package_name}"
    fi

    local prev_head=""
    if git fetch "${remote_name}" "${DEFAULT_BRANCH}" 2>/dev/null; then
        prev_head="$(git rev-parse FETCH_HEAD)"
        log "  previous package HEAD: ${prev_head}"
    else
        log "  destination ${DEFAULT_BRANCH} not reachable; will create initial distribution commit"
    fi

    # Build the assembled tree in the monorepo object database using a
    # temporary index (never touch the monorepo working index).
    local tmp_index
    tmp_index="$(mktemp)" || die "failed to create temp index"
    rm -f "${tmp_index}"
    export GIT_INDEX_FILE="${tmp_index}"

    # Initialize empty index.
    git --git-dir="${MONOREPO_ROOT}/.git" read-tree --empty \
        || { unset GIT_INDEX_FILE; rm -f "${tmp_index}"; die "failed to initialize index"; }

    # Populate index from assembled tree.
    (
        cd "${pkg_root}" || die "cannot cd to package tree ${pkg_root}"
        git --git-dir="${MONOREPO_ROOT}/.git" add -A
    ) || { unset GIT_INDEX_FILE; rm -f "${tmp_index}"; die "failed to stage assembled tree"; }

    local assembled_tree
    assembled_tree="$(git --git-dir="${MONOREPO_ROOT}/.git" write-tree)" \
        || { unset GIT_INDEX_FILE; rm -f "${tmp_index}"; die "failed to write assembled tree"; }
    log "  assembled distribution tree: ${assembled_tree}"

    unset GIT_INDEX_FILE
    rm -f "${tmp_index}"

    # Fetch the subtree split commit into monorepo (already there, but ensure ref).
    # Create the distribution merge commit.
    local parents=()
    if [ -n "${prev_head}" ]; then
        parents+=("-p" "${prev_head}")
    fi
    parents+=("-p" "${split_commit}")

    local dist_commit
    dist_commit="$(git -c user.email="distribution@a2a-forge.local" \
                     -c user.name="A2A Forge Distribution" \
                     commit-tree "${assembled_tree}" "${parents[@]}" \
                     -m "Distribution of a2a-forge/${package_name} from monorepo" )" \
        || die "failed to create distribution commit for ${package_name}"
    log "  distribution commit: ${dist_commit}"

    # Verify tree matches assembled.
    local commit_tree
    commit_tree="$(git rev-parse "${dist_commit}^{tree}")"
    if [ "${commit_tree}" != "${assembled_tree}" ]; then
        die "distribution commit tree (${commit_tree}) does not match assembled tree (${assembled_tree})"
    fi
    log "  tree verification: OK"

    # Detect independent package repository commits: if prev_head exists and
    # is not an ancestor of dist_commit's first parent lineage, stop.
    if [ -n "${prev_head}" ]; then
        # Check that prev_head is reachable as an ancestor of dist_commit.
        if ! git merge-base --is-ancestor "${prev_head}" "${dist_commit}"; then
            die "package repository has independent commits not in distribution history; aborting"
        fi
    fi

    # Push as fast-forward.
    git push "${remote_name}" "${dist_commit}:refs/heads/${DEFAULT_BRANCH}" \
        || die "failed to push ${package_name} to ${github_url}"
    log "  pushed ${package_name} distribution commit to ${github_url}:${DEFAULT_BRANCH}"
}

###############################################################################
# Main
###############################################################################

parse_args() {
    if [ $# -eq 0 ]; then
        usage
    fi

    while [ $# -gt 0 ]; do
        case "$1" in
            --all)
                PROCESS_ALL=1
                shift
                ;;
            --package)
                if [ $# -lt 2 ]; then
                    die "--package requires a package name"
                fi
                PACKAGE_NAME="$2"
                shift 2
                ;;
            --push)
                DO_PUSH=1
                shift
                ;;
            --dry-run)
                DRY_RUN=1
                shift
                ;;
            --help|-h)
                usage
                ;;
            *)
                die "unknown argument: $1"
                ;;
        esac
    done

    if [ -z "${PROCESS_ALL:-}" ] && [ -z "${PACKAGE_NAME}" ]; then
        die "specify --all or --package NAME"
    fi

    if [ -n "${PACKAGE_NAME}" ] && ! validate_package_name "${PACKAGE_NAME}"; then
        die "unknown package: ${PACKAGE_NAME} (valid: $(printf '%s ' "${PACKAGE_MAPPINGS[@]%%|*}"))"
    fi
}

main() {
    parse_args "$@"

    MONOREPO_ROOT="$(git rev-parse --show-toplevel)" \
        || die "not inside a Git repository"

    cd "${MONOREPO_ROOT}" || die "cannot cd to monorepo root"

    log "monorepo root: ${MONOREPO_ROOT}"

    if [ "${DO_PUSH}" -eq 1 ]; then
        require_clean_worktree
    fi

    # Build the list of packages to process.
    local -a packages=()
    if [ -n "${PACKAGE_NAME}" ]; then
        packages+=("${PACKAGE_NAME}")
    else
        for entry in "${PACKAGE_MAPPINGS[@]}"; do
            packages+=("${entry%%|*}")
        done
    fi

    local failures=0

    for package_name in "${packages[@]}"; do
        log "============================================================"
        log "Processing package: ${package_name}"
        log "============================================================"

        local mapping package_dir env_var github_url
        mapping="$(find_mapping "${package_name}")" \
            || die "no mapping for ${package_name}"
        package_dir="$(mapping_field "${mapping}" 1)"
        env_var="$(mapping_field "${mapping}" 2)"
        github_url="$(resolve_github_url "${env_var}")"

        # Validate package directory exists.
        if [ ! -d "${MONOREPO_ROOT}/${package_dir}" ]; then
            die "package directory not found: ${package_dir}"
        fi

        # Step 1: Generate split.
        local split_commit
        split_commit="$(generate_split "${package_name}" "${package_dir}")" \
            || { failures=$((failures + 1)); continue; }

        # Step 2: Assemble package tree in temp dir.
        local work_dir
        work_dir="$(mktemp -d)" || die "failed to create temp directory"
        # Ensure cleanup on exit.
        if ! is_dry_run; then
            trap "rm -rf '${work_dir}'" EXIT
        fi

        local pkg_root
        pkg_root="$(assemble_package_tree "${package_name}" "${package_dir}" "${split_commit}" "${work_dir}")" \
            || { failures=$((failures + 1)); continue; }

        # Step 3: Validate.
        validate_package_tree "${pkg_root}" "${package_name}" \
            || { failures=$((failures + 1)); continue; }

        # Step 4: Push (only if --push and URLs configured).
        if [ "${DO_PUSH}" -eq 1 ]; then
            push_to_github "${package_name}" "${package_dir}" "${github_url}" "${pkg_root}" \
                || { failures=$((failures + 1)); continue; }
        else
            log "  --push not given; skipping remote synchronization"
        fi

        log "package ${package_name}: OK"
    done

    log "============================================================"
    if [ "${failures}" -eq 0 ]; then
        log "All packages processed successfully."
        exit 0
    else
        log "${failures} package(s) failed."
        exit 1
    fi
}

main "$@"
