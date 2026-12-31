package stripefake

import (
	"bufio"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"sync"
)

const missing = "stripe-fake is not installed. Run `npm install --save-dev stripe-fake` or " +
	"`composer require --dev jonobuilds/stripe-fake`, or set STRIPE_FAKE_URL to a server that runs already"

// held keeps the input of the server open. The server stops when it closes: when the tests are over, however they end.
var held io.WriteCloser

// started has the address of the server, which starts once for each program of tests.
var started = sync.OnceValues(func() (string, error) {
	program, err := find()
	if err != nil {
		return "", err
	}
	server := exec.Command(program, "--port=0", "--stop-with-stdin")
	server.Stderr = os.Stderr
	if held, err = server.StdinPipe(); err != nil {
		return "", err
	}
	output, err := server.StdoutPipe()
	if err != nil {
		return "", err
	}
	if err := server.Start(); err != nil {
		return "", fmt.Errorf("%s did not start: %w", program, err)
	}
	line, _ := bufio.NewReader(output).ReadString('\n')
	for _, word := range strings.Fields(line) {
		if strings.HasPrefix(word, "http://") {
			return word, nil
		}
	}
	return "", fmt.Errorf("%s did not start. It said: %s", program, line)
})

func address() (string, error) {
	if url := os.Getenv("STRIPE_FAKE_URL"); url != "" {
		return strings.TrimRight(url, "/"), nil
	}
	return started()
}

// find looks for the command from the folder of the package upwards, which is where its tests run, and then in the PATH.
func find() (string, error) {
	// npm and Composer each write a script of their own for Windows, beside one that Windows cannot start.
	names := []string{"stripe-fake"}
	if runtime.GOOS == "windows" {
		names = []string{"stripe-fake.exe", "stripe-fake.cmd", "stripe-fake.bat"}
	}
	folder, err := os.Getwd()
	if err != nil {
		return "", err
	}
	var places []string
	for {
		places = append(places, filepath.Join(folder, "node_modules", ".bin"), filepath.Join(folder, "vendor", "bin"))
		above := filepath.Dir(folder)
		if above == folder {
			break
		}
		folder = above
	}
	for _, place := range append(places, filepath.SplitList(os.Getenv("PATH"))...) {
		for _, name := range names {
			program := filepath.Join(place, name)
			if file, err := os.Stat(program); place != "" && err == nil && !file.IsDir() {
				return program, nil
			}
		}
	}
	return "", errors.New(missing)
}
