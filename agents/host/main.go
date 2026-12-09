package main

import (
	"bytes"
	"context"
	"encoding/hex"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"log"
	"math"
	"net/http"
	"net/url"
	"os"
	ossignal "os/signal"
	"strings"
	"time"

	"github.com/shirou/gopsutil/v4/cpu"
	"github.com/shirou/gopsutil/v4/disk"
	"github.com/shirou/gopsutil/v4/mem"
)

type config struct {
	Server          string            `json:"server"`
	Token           string            `json:"token"`
	IntervalSeconds int               `json:"interval_seconds"`
	Disks           map[string]string `json:"disks"`
}

type metrics struct {
	Scope  string             `json:"scope"`
	CPU    *float64           `json:"cpu,omitempty"`
	Memory *float64           `json:"memory,omitempty"`
	Disks  map[string]float64 `json:"disks,omitempty"`
}

type signal struct {
	Metrics metrics `json:"metrics"`
}

func (c config) endpoint() (string, error) {
	server, err := url.Parse(c.Server)
	if err != nil || server.Scheme != "https" || server.Hostname() == "" || server.User != nil || server.RawQuery != "" || server.Fragment != "" {
		return "", errors.New("server must be the HTTPS installation URL")
	}
	if raw, err := hex.DecodeString(c.Token); err != nil || len(raw) != 32 {
		return "", errors.New("invalid or missing agent token")
	}
	server.Path = strings.TrimRight(server.Path, "/") + "/index.php"
	server.RawPath = ""
	server.RawQuery = "api=v1/signal"
	return server.String(), nil
}

func bounded(value float64) *float64 {
	if math.IsNaN(value) || math.IsInf(value, 0) || value < 0 || value > 100 {
		return nil
	}
	return &value
}

func collect(ctx context.Context, mounts map[string]string) metrics {
	data := metrics{Scope: "host", Disks: make(map[string]float64)}
	if percentage, err := cpu.PercentWithContext(ctx, time.Second, false); err == nil && len(percentage) > 0 {
		data.CPU = bounded(percentage[0])
	}
	if stats, err := mem.VirtualMemoryWithContext(ctx); err == nil {
		data.Memory = bounded(stats.UsedPercent)
	}
	for label, mount := range mounts {
		if stats, err := disk.UsageWithContext(ctx, mount); err == nil {
			if value := bounded(stats.UsedPercent); value != nil {
				data.Disks[label] = *value
			}
		}
	}
	return data
}

func send(client *http.Client, endpoint, token string, measurements metrics) error {
	body, err := json.Marshal(signal{Metrics: measurements})
	if err != nil {
		return err
	}
	request, err := http.NewRequest(http.MethodPost, endpoint, bytes.NewReader(body))
	if err != nil {
		return errors.New("cannot build signal")
	}
	request.Header.Set("Authorization", "Bearer "+token)
	request.Header.Set("Content-Type", "application/json")
	response, err := client.Do(request)
	if err != nil {
		return errors.New("Digital Health is unreachable")
	}
	defer response.Body.Close()
	_, _ = io.Copy(io.Discard, io.LimitReader(response.Body, 4096))
	if response.StatusCode != http.StatusOK {
		return fmt.Errorf("signal rejected with HTTP %d", response.StatusCode)
	}
	return nil
}

func main() {
	path := flag.String("config", "agent.json", "path to private config")
	once := flag.Bool("once", false, "send one signal and exit")
	flag.Parse()
	content, err := os.ReadFile(*path)
	if err != nil {
		log.Fatal("cannot read private config")
	}
	var settings config
	if err := json.Unmarshal(content, &settings); err != nil {
		log.Fatal("cannot parse private config")
	}
	if token := os.Getenv("DH_AGENT_TOKEN"); token != "" {
		settings.Token = token
	}
	endpoint, err := settings.endpoint()
	if err != nil {
		log.Fatal(err)
	}
	if settings.IntervalSeconds == 0 {
		settings.IntervalSeconds = 60
	}
	if settings.IntervalSeconds < 15 || settings.IntervalSeconds > 3600 || len(settings.Disks) > 12 {
		log.Fatal("interval must be 15 to 3600 seconds and up to 12 disks")
	}
	ctx, stop := ossignal.NotifyContext(context.Background(), os.Interrupt)
	defer stop()
	client := &http.Client{Timeout: 8 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	timer := time.NewTicker(time.Duration(settings.IntervalSeconds) * time.Second)
	defer timer.Stop()
	for {
		err := send(client, endpoint, settings.Token, collect(ctx, settings.Disks))
		if err != nil {
			log.Print(err)
		}
		if *once {
			if err != nil {
				os.Exit(1)
			}
			return
		}
		select {
		case <-ctx.Done():
			return
		case <-timer.C:
		}
	}
}
