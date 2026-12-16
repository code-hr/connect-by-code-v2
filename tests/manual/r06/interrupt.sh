# R06 interruption (sourced by korak-r06.sh): a refresh killed with SIGKILL after its first product write,
# then the queue's recovery in a new process.
step "$DIR/r06/interrupt.php" prepare
sbx_wp eval-file "$DIR/r06/interrupt.php" kill >"$SBX/kill.log" 2>&1
echo "INFO  prekinuti proces: izlaz $? ($(grep -v Killed "$SBX/kill.log" | tr "\n" " " | cut -c1-200))"
step "$DIR/r06/interrupt.php" resume
