#!/usr/bin/env python3
"""Exercise macOS CI setup and build coordination without Homebrew, Docker or PHP."""

import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import textwrap
import unittest


PIPELINE = Path(__file__).resolve().parents[2] / "azure-pipelines.yml"
MOCKS = r"""
brew() {
    case "$1" in
        list)
            if [[ "$4" == re2c && ( "$SCENARIO" == missing || "$SCENARIO" == install_failure || "$SCENARIO" == cached_re2c ) ]]; then
                return 1
            fi
            if [[ "$4" == re2c ]]; then
                mkdir -p "$brew_prefix/opt/re2c/bin"
                printf '#!/usr/bin/env bash\necho "re2c 4.6"\n' > "$brew_prefix/opt/re2c/bin/re2c"
            fi
            echo "$4 1.0" ;;
        install)
            echo "INSTALL $*"
            [[ "$SCENARIO" != install_failure ]] || return 1
            if [[ " $* " == *" re2c "* ]]; then
                mkdir -p "$brew_prefix/opt/re2c/bin"
                printf '#!/usr/bin/env bash\necho "re2c 4.6"\n' > "$brew_prefix/opt/re2c/bin/re2c"
                chmod +x "$brew_prefix/opt/re2c/bin/re2c"
            fi ;;
        *) echo "Unexpected brew command: $*" >&2; return 1 ;;
    esac
}
tool_present() {
    [[ -f "$CI_TOOLS_DIR/bin/$1" ]] && return 0
    [[ "$SCENARIO" != missing && "$SCENARIO" != checksum_failure ]] || return 1
    [[ "$1" != docker || "$SCENARIO" != docker_unavailable ]]
}
curl() {
    echo "FETCH ${@: -1}"
    touch "$5"
}
shasum() {
    cat > /dev/null
    [[ "$SCENARIO" != checksum_failure ]]
}
tar() {
    case "$2" in
        *docker.tgz) mkdir -p "$4/docker"; touch "$4/docker/docker" ;;
        *lima.tar.gz) mkdir -p "$4/bin"; touch "$4/bin/limactl" ;;
        *) return 1 ;;
    esac
}
limactl() {
    tool_present limactl || return 1
    echo "limactl version 2.3.1"
}
colima() {
    if [[ "$1" == version ]]; then
        tool_present colima || return 1
        echo "colima version 0.10.3"
        return 0
    fi
    if [[ "$1" == delete ]]; then
        echo "COLIMA_DELETE"
        return 0
    fi
    echo "COLIMA_LOG"
    [[ "$SCENARIO" != colima_failure ]] || return 7
    if [[ "$SCENARIO" == colima_flaky && ! -f "$TEST_ROOT/colima-failed-once" ]]; then
        touch "$TEST_ROOT/colima-failed-once"
        return 7
    fi
    for ((i=0; i<100; i++)); do
        [[ ! -f "$TEST_ROOT/build-started" ]] || return 0
        command sleep 0.05
    done
    echo "Build did not start alongside Colima" >&2
    return 1
}
docker() {
    if [[ "$1" != --version ]]; then
        echo "DOCKER $*"
    fi
    case "$1" in
        --version)
            tool_present docker || return 1
            echo "Docker version 29.10.2" ;;
        info) [[ "$SCENARIO" != docker_failure ]] ;;
        run)
            [[ "$SA_PASSWORD" == "$SQLCMDPASSWORD" && "$*" == *"-e SA_PASSWORD"* ]] || return 1
            [[ "$SCENARIO" != container_failure ]] ;;
        logs) echo "CONTAINER_DIAGNOSTICS" ;;
        *) return 1 ;;
    esac
}
sqlcmd() {
    [[ "$SQLCMDPASSWORD" == mock-password && "$*" != *" -P "* ]] || return 1
    [[ "$*" == *"-b -l 5 -t 5"* ]] || return 1
    echo probe >> "$TEST_ROOT/probes"
    touch "$TEST_ROOT/sql-probed"
    if [[ "$SCENARIO" == readiness_timeout ]]; then return 1; fi
    if [[ "$SCENARIO" == delayed_ready && $(wc -l < "$TEST_ROOT/probes") -lt 3 ]]; then
        return 1
    fi
    echo "SQL_READY"
}
make() {
    echo "MAKE"
    [[ "$SCENARIO" != make_failure ]]
}
sysctl() { echo 2; }
sleep() { :; }
mktemp() {
    if [[ "$1" == -d ]]; then
        mkdir -p "$TEST_ROOT/downloads"
        echo "$TEST_ROOT/downloads"
        return
    fi
    : > "$TEST_ROOT/setup.log"
    echo "$TEST_ROOT/setup.log"
}
"""
BUILDCONF = r"""#!/usr/bin/env bash
touch "$TEST_ROOT/build-started"
if [[ "$SCENARIO" == buildconf_failure ]]; then exit 17; fi
if [[ "$SCENARIO" == success || "$SCENARIO" == delayed_ready ]]; then
    for ((i=0; i<100; i++)); do
        if [[ -f "$TEST_ROOT/sql-probed" ]]; then exit 0; fi
        sleep 0.05
    done
    echo "SQL setup did not run alongside buildconf" >&2
    exit 1
fi
"""


class MacOSCISetupTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.bash = shutil.which("bash")
        if cls.bash is None:
            raise RuntimeError("Bash is required to exercise the macOS CI setup.")
        cls.pipeline = PIPELINE.read_text(encoding="utf-8").split("- job: Linux\n")[0]
        cls.build = cls.step("Build PHP with Drivers and Start SQL Server")
        prerequisites = cls.step("Install Prerequisites")
        cls.install = 'brew_prefix="$TEST_ROOT/brew"\n' + prerequisites[
            prerequisites.index("missing=()"):prerequisites.index('echo "Setting up environment..."')
        ]

    @classmethod
    def step(cls, name):
        end = cls.pipeline.index(f"    displayName: '{name}'")
        start = cls.pipeline.rindex("  - script: |\n", 0, end) + len("  - script: |\n")
        return textwrap.dedent(cls.pipeline[start:end])

    def run_script(self, script, scenario, root):
        script = script.replace("$(Build.SourcesDirectory)", "$TEST_ROOT")
        script = script.replace("$(sqlUser)", "sa").replace("$(phpver)", "8.5")
        script = re.sub(r"\$\((docker|lima|colima)(Version|Sha256)\)", r"\1-\2", script)
        return subprocess.run(
            [self.bash, "--noprofile", "--norc", "-s"],
            input=MOCKS + "\nset -e\n" + script + "\necho STEP_VERIFIED\n",
            text=True,
            capture_output=True,
            env={
                **os.environ,
                "SCENARIO": scenario,
                "TEST_ROOT": root.as_posix(),
                "SQLCMDPASSWORD": "mock-password",
                "RE2C_CACHE_DIR": (root / "re2c-cache").as_posix(),
                "CI_TOOLS_DIR": (root / "tools").as_posix(),
            },
            timeout=15,
        )

    def run_build(self, scenario):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            php = root / "php-src"
            (php / "modules").mkdir(parents=True)
            for name in ("sqlsrv.so", "pdo_sqlsrv.so"):
                (php / "modules" / name).touch()
            scripts = {
                "buildconf": BUILDCONF,
                "configure": '#!/usr/bin/env bash\n[[ "$SCENARIO" != configure_failure ]]\n',
            }
            for name, body in scripts.items():
                path = php / name
                path.write_text(body, encoding="utf-8", newline="\n")
                path.chmod(0o755)
            result = self.run_script(self.build, scenario, root)
            self.assertFalse((root / "setup.log").exists(), result.stdout + result.stderr)
            self.assertNotIn("mock-password", result.stdout + result.stderr)
            probes = root / "probes"
            return result, len(probes.read_text().splitlines()) if probes.exists() else 0

    def run_install(self, scenario, cached_re2c=False):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            if cached_re2c:
                re2c = root / "re2c-cache" / "bin" / "re2c"
                re2c.parent.mkdir(parents=True)
                re2c.write_text('#!/usr/bin/env bash\necho "re2c 4.6"\n', encoding="utf-8", newline="\n")
                re2c.chmod(0o755)
            result = self.run_script(self.install, scenario, root)
            output = result.stdout + result.stderr
            installs = [line for line in result.stdout.splitlines() if line.startswith("INSTALL ")]
            fetches = [line for line in result.stdout.splitlines() if line.startswith("FETCH ")]
            return result, output, installs, fetches, (root / "re2c-cache" / "bin" / "re2c").exists()

    def test_installed_tools_are_reused(self):
        result, output, installs, fetches, cached = self.run_install("reuse")
        self.assertEqual(result.returncode, 0, output)
        self.assertEqual((installs, fetches), ([], []))
        self.assertTrue(cached, "Installed re2c was not copied into the pipeline cache")
        for tool in ("re2c", "Docker version", "limactl version", "colima version"):
            self.assertIn(f"Reusing {tool}", result.stdout)

    def test_cached_re2c_avoids_homebrew_build(self):
        result, output, installs, fetches, _ = self.run_install("cached_re2c", cached_re2c=True)
        self.assertEqual(result.returncode, 0, output)
        self.assertEqual((installs, fetches), ([], []))
        self.assertIn("Reusing cached re2c 4.6", result.stdout)
        self.assertIn("##vso[task.prependpath]", result.stdout)

    def test_missing_tools_use_release_binaries_and_cache_re2c(self):
        result, output, installs, fetches, cached = self.run_install("docker_unavailable")
        self.assertEqual(result.returncode, 0, output)
        self.assertEqual(installs, [])
        self.assertEqual(len(fetches), 1)
        self.assertIn("docker-docker-Version.tgz", fetches[0])

        result, output, installs, fetches, cached = self.run_install("missing")
        self.assertEqual(result.returncode, 0, output)
        self.assertEqual(installs, ["INSTALL install --formula re2c"])
        self.assertEqual(len(fetches), 3)
        self.assertTrue(cached, "Built re2c was not copied into the pipeline cache")
        self.assertIn("STEP_VERIFIED", result.stdout)

    def test_install_and_checksum_failures_stop_the_step(self):
        for scenario in ("install_failure", "checksum_failure"):
            with self.subTest(scenario=scenario):
                result, output, *_ = self.run_install(scenario)
                self.assertNotEqual(result.returncode, 0, output)
                self.assertNotIn("STEP_VERIFIED", result.stdout)

    def test_sql_setup_overlaps_build_and_retries_until_ready(self):
        for scenario, count in (("success", 1), ("delayed_ready", 3), ("colima_flaky", 1)):
            with self.subTest(scenario=scenario):
                result, probes = self.run_build(scenario)
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertEqual(probes, count)
                self.assertIn("STEP_VERIFIED", result.stdout)
                self.assertIn("SQL_READY", result.stdout)
                self.assertEqual(result.stdout.count("COLIMA_DELETE"), 1 if scenario == "colima_flaky" else 0)

    def test_setup_failures_cannot_be_hidden_by_successful_build(self):
        for scenario in ("colima_failure", "docker_failure", "container_failure", "readiness_timeout"):
            with self.subTest(scenario=scenario):
                result, probes = self.run_build(scenario)
                self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertNotIn("STEP_VERIFIED", result.stdout)
                self.assertIn("SQL Server setup failed", result.stdout)
                self.assertIn("COLIMA_LOG", result.stdout)
                if scenario == "readiness_timeout":
                    self.assertEqual(probes, 60)
                    self.assertIn("CONTAINER_DIAGNOSTICS", result.stdout)
                else:
                    self.assertEqual(probes, 0)
                if scenario == "colima_failure":
                    self.assertEqual(result.stdout.count("COLIMA_LOG"), 3)
                    self.assertIn("Colima did not start after 3 attempts", result.stdout)

    def test_build_failures_still_join_setup_and_print_its_log(self):
        for scenario in ("buildconf_failure", "configure_failure", "make_failure"):
            with self.subTest(scenario=scenario):
                result, probes = self.run_build(scenario)
                self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertNotIn("STEP_VERIFIED", result.stdout)
                self.assertEqual(probes, 1)
                self.assertIn("SQL_READY", result.stdout)

    def test_macos_shell_syntax(self):
        for script in re.findall(r"  - script: \|\n(.*?)    displayName:", self.pipeline, re.S):
            result = subprocess.run(
                [self.bash, "--noprofile", "--norc", "-n"],
                input=textwrap.dedent(script),
                text=True,
                capture_output=True,
                timeout=10,
            )
            self.assertEqual(result.returncode, 0, result.stderr)


if __name__ == "__main__":
    unittest.main()
