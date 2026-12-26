# Review Asterism tools with Ansible

Run this example in a disposable Asterism checkout after `composer install`.
Use PHP CLI and Ansible Core on the same host. The playbook targets
`localhost` and reads the [local issue tracker spec](../issues.yaml).
It never calls the tracker or changes the running gateway's configuration.

From the repository root, preview the initial allowlist and apply it.

```sh
play=docs/examples/ansible/playbook.yaml
ansible-playbook -i localhost, "$play"
ansible-playbook -i localhost, "$play" -e demo_action=apply
```

Preview stages a [Jinja template](asterism.yaml.j2), runs `asterism:validate`
and checks both users with `--report --dry-run`. Both reports apply local
access rules to the same specification. Neither publishes a catalog.
Use preview instead of Ansible check mode so the CLI can read the staged
files. The playbook supplies temporary random verifiers through the
process environment. The profile contains only environment references.

Review the output of `asterism:discover tracker --user=reviewer --candidates`.
The first run lists `create_issue` as a candidate. Both users can see
only `tr_list_issues`. To approve the additional operation, preview the
new list, check both filtered reports and explicitly apply the same list.

```sh
reviewed='{"approved_tools":["list_issues","create_issue"]}'
ansible-playbook -i localhost, "$play" -e "$reviewed"
ansible-playbook -i localhost, "$play" -e "$reviewed" -e demo_action=apply
ansible-playbook -i localhost, "$play" -e demo_action=rollback
```

Only `reviewer` gains `tr_create_issue`. Rollback revalidates the preceding
profile and restores read-only access for both users. The playbook keeps
one previous root and the referenced specifications under the ignored
`config/asterism/ansible-demo/` directory. Reapplying an unchanged root
preserves the rollback point.

For Semaphore, use [variables.yaml](variables.yaml) as the non-secret
variable group, run one job at a time and keep the same working directory
between jobs. Edit `approved_tools` by hand. Keep `demo_action` set to
`preview` until review is complete. For live deployments, follow the
[operations guide](../../operations.md#publish-configuration-through-semaphore).
